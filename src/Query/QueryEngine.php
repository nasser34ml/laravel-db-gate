<?php

namespace ThirtyFourML\DbGate\Query;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Investigation;
use ThirtyFourML\DbGate\Policy\Policy;
use ThirtyFourML\DbGate\Policy\Resource;

/** Structured queries. The server builds all SQL; the agent only picks names from the policy and sends values. */
class QueryEngine
{
    private const MAX_FILTERS = 10;

    private const MAX_VALUES = 100;

    private const MAX_DEPTH = 6;

    private const MAX_PARENTS_WITH_INCLUDE = 20;

    private const KEY = 'gate_key';

    public function __construct(private readonly Policy $policy, private readonly References $references) {}

    /**
     * Checks everything that does not need the database.
     *
     * @param  array<string, mixed>  $input
     * @return array{shape: string, resources: list<string>}
     */
    public function validate(Investigation $investigation, array $input): array
    {
        $this->only($input, ['resource', 'from_ref', 'relation', 'select', 'filters', 'order_by', 'include', 'aggregate', 'limit'], 'query');
        [$resource] = $this->target($investigation, $input);

        $select = $this->fields($resource, $input['select'] ?? null);
        $filters = $this->filters($resource, $input['filters'] ?? []);
        $order = $this->order($resource, $input['order_by'] ?? []);
        $includes = $this->includes($investigation, $resource, $input['include'] ?? []);
        $group = $this->grouping($resource, $input);

        if (isset($input['limit']) && (! is_int($input['limit']) || $input['limit'] < 1)) {
            $this->invalid('limit must be a whole number of 1 or more.');
        }

        return [
            'shape' => json_encode(array_filter([
                'resource' => $resource->name,
                'relation' => $input['relation'] ?? null,
                'select' => $group === null ? $select : null,
                'filters' => array_map(fn (array $f): string => "{$f['field']} {$f['op']} ?", $filters),
                'order_by' => array_map(fn (array $o): string => implode(' ', $o), $order),
                'include' => array_keys($includes),
                'group_by' => $group,
            ], fn (mixed $value): bool => $value !== null && $value !== [])),
            'resources' => array_values(array_unique([$resource->name, ...array_map(fn (array $i): string => $i['resource']->name, array_values($includes))])),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{rows: list<array<string, mixed>>, truncated: bool, count: int}
     */
    public function run(Connection $connection, Investigation $investigation, array $input, int $maxRows): array
    {
        [$resource, $path] = $this->target($investigation, $input);
        $limit = min($input['limit'] ?? $maxRows, $maxRows);
        $query = $this->base($connection, $investigation, $resource, $path);

        foreach ($this->filters($resource, $input['filters'] ?? []) as $filter) {
            $this->apply($query, $filter);
        }

        $group = $this->grouping($resource, $input);
        if ($group !== null) {
            $rows = $query->select($group)->selectRaw('COUNT(*) AS `count`')->when($group !== [], fn (Builder $q): Builder => $q->groupBy($group))
                ->orderByDesc('count')->limit($limit + 1)->get()->map(fn (object $row): array => (array) $row)->all();

            return ['rows' => array_slice($rows, 0, $limit), 'truncated' => count($rows) > $limit, 'count' => min(count($rows), $limit)];
        }

        foreach ($this->order($resource, $input['order_by'] ?? []) as [$field, $direction]) {
            $query->orderBy($field, $direction);
        }

        $includes = $this->includes($investigation, $resource, $input['include'] ?? []);
        if ($includes !== []) {
            $limit = min($limit, self::MAX_PARENTS_WITH_INCLUDE);
        }

        $rows = $this->rows($query, $resource, $this->fields($resource, $input['select'] ?? null), $limit);
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $count = count($rows);
        $result = [];

        foreach ($rows as $row) {
            $rowPath = $this->extend($path, $resource, $row[self::KEY]);
            $visible = ['row_ref' => $this->references->issue($investigation, $rowPath)] + $this->withoutKey($row);

            foreach ($includes as $name => $include) {
                $childPath = [...$rowPath, [$name]];
                $room = max(0, min($include['limit'], $maxRows - $count));
                $children = $this->rows($this->base($connection, $investigation, $include['resource'], $childPath), $include['resource'], $include['select'], $room);
                $truncated = $truncated || count($children) > $room;
                $children = array_slice($children, 0, $room);
                $count += count($children);
                $visible[$name] = array_map(fn (array $child): array => [
                    'row_ref' => $this->references->issue($investigation, $this->extend($childPath, $include['resource'], $child[self::KEY])),
                ] + $this->withoutKey($child), $children);
            }

            $result[] = $visible;
        }

        return ['rows' => $result, 'truncated' => $truncated, 'count' => $count];
    }

    /** A query on one resource that is already limited to what this investigation may read. */
    public function scoped(Connection $connection, Investigation $investigation, string $resource): Builder
    {
        $resource = $this->policy->resource($investigation->profile, $resource);
        $path = $this->isRecordScope($investigation) ? $this->rootPath($investigation, $resource) : [];

        return $this->base($connection, $investigation, $resource, $path);
    }

    /**
     * Finds the resource a query reads and the path that leads to it.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: \ThirtyFourML\DbGate\Policy\Resource, 1: list<list<string>>}
     */
    private function target(Investigation $investigation, array $input): array
    {
        if (isset($input['from_ref']) || isset($input['relation'])) {
            if (isset($input['resource']) || ! isset($input['from_ref'], $input['relation'])) {
                $this->invalid('Send either resource, or from_ref together with relation.');
            }

            $path = $this->references->path($investigation, $input['from_ref']);
            if (count($path) >= self::MAX_DEPTH) {
                $this->invalid('This chain of relations is too long.');
            }

            $parent = $this->resourceAt($investigation, $path);
            $relation = is_string($input['relation']) ? $input['relation'] : '';

            return [$this->related($investigation, $parent, $relation), [...$path, [$relation]]];
        }

        if (! is_string($input['resource'] ?? null)) {
            $this->invalid('resource is required.');
        }

        $resource = $this->policy->resource($investigation->profile, $input['resource']);

        return [$resource, $this->isRecordScope($investigation) ? $this->rootPath($investigation, $resource) : []];
    }

    /**
     * Applies the scope. Every hop in the path is checked again in the database, from the root down.
     *
     * @param  list<list<string>>  $path
     */
    private function base(Connection $connection, Investigation $investigation, Resource $resource, array $path): Builder
    {
        $query = $this->view($connection, $investigation, $resource);

        if ($path === []) {
            return $query;
        }

        $current = $this->policy->resource($investigation->profile, $path[0][0]);

        if ($this->isRecordScope($investigation)
            && ($current->name !== $investigation->resource || $path[0][1] !== $investigation->resource_key)) {
            throw new GateException('scope_denied', 'That record is outside this investigation.', 403);
        }
        if (count($path) === 1) {
            return $query->where($current->key, $path[0][1]);
        }

        $row = $this->view($connection, $investigation, $current)->where($current->key, $path[0][1])->first();

        foreach (array_slice($path, 1) as $hop) {
            $relation = $current->relations[$hop[0]] ?? null;
            $value = $relation === null || $row === null ? null : ((array) $row)[$relation['local']];

            if ($value === null) {
                return $query->whereRaw('1 = 0');
            }
            if (! isset($hop[1])) {
                return $query->where($relation['foreign'], $value);
            }

            $current = $this->related($investigation, $current, $hop[0]);
            $row = $this->view($connection, $investigation, $current)
                ->where($relation['foreign'], $value)->where($current->key, $hop[1])->first();
        }

        throw new GateException('scope_denied', 'That record is outside this investigation.', 403);
    }

    private function view(Connection $connection, Investigation $investigation, Resource $resource): Builder
    {
        $query = $connection->table($resource->view);

        if ($resource->tenantColumn !== null) {
            if ($investigation->tenant === null) {
                throw new GateException('scope_denied', 'This resource needs an investigation with a tenant.', 403);
            }
            $query->where(Policy::TENANT_FIELD, $investigation->tenant);
        }

        return $query;
    }

    /**
     * @param  list<string>  $select
     * @return list<array<string, mixed>>
     */
    private function rows(Builder $query, Resource $resource, array $select, int $limit): array
    {
        $hasKey = isset($resource->fields[$resource->key]);
        $columns = array_map(fn (string $field): string => "{$resource->view}.{$field}", $select);

        if ($hasKey) {
            $columns[] = "{$resource->view}.{$resource->key} as ".self::KEY;
            $query->orderBy($resource->key); // a stable order when the requested one has ties
        }

        return $query->select($columns)->limit($limit + 1)->get()
            ->map(fn (object $row): array => (array) $row + [self::KEY => null])->all();
    }

    /**
     * @param  list<list<string>>  $path
     * @return list<list<string>>
     */
    private function extend(array $path, Resource $resource, mixed $key): array
    {
        if ($path === [] || (count($path) === 1 && $path[0][0] === $resource->name && isset($path[0][1]))) {
            return [[$resource->name, (string) $key]];
        }

        $relation = array_pop($path)[0];

        return [...$path, [$relation, (string) $key]];
    }

    /** @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutKey(array $row): array
    {
        unset($row[self::KEY]);

        return $row;
    }

    /** @return list<list<string>> */
    private function rootPath(Investigation $investigation, Resource $resource): array
    {
        if ($resource->name !== $investigation->resource) {
            throw new GateException('scope_denied', "Start from [{$investigation->resource}], then follow a relation with from_ref.", 403);
        }

        return [[$resource->name, (string) $investigation->resource_key]];
    }

    /** @param  list<list<string>>  $path */
    private function resourceAt(Investigation $investigation, array $path): Resource
    {
        $resource = $this->policy->resource($investigation->profile, $path[0][0]);

        foreach (array_slice($path, 1) as [$relation]) {
            $resource = $this->related($investigation, $resource, $relation);
        }

        return $resource;
    }

    private function related(Investigation $investigation, Resource $parent, string $relation): Resource
    {
        $target = $parent->relations[$relation]['resource']
            ?? throw new GateException('relation_unavailable', "[{$parent->name}] has no such relation. Describe the resource to see its relations.");

        return $this->policy->resource($investigation->profile, $target);
    }

    private function isRecordScope(Investigation $investigation): bool
    {
        return $this->policy->profile($investigation->profile)['scope'] === 'record';
    }

    /** @return list<string> */
    private function fields(Resource $resource, mixed $select): array
    {
        if ($select === null) {
            return $resource->visible();
        }
        if (! is_array($select) || ! array_is_list($select) || $select === []) {
            $this->invalid('select must be a list of field names.');
        }
        foreach ($select as $field) {
            if (! is_string($field) || ! in_array($field, $resource->visible(), true)) {
                $this->fieldUnavailable($resource);
            }
        }

        return array_values(array_unique($select));
    }

    /** @return list<array{field: string, op: string, value: mixed}> */
    private function filters(Resource $resource, mixed $filters): array
    {
        if (! is_array($filters) || ! array_is_list($filters) || count($filters) > self::MAX_FILTERS) {
            $this->invalid('filters must be a list of at most '.self::MAX_FILTERS.' items: {"field", "op", "value"}.');
        }

        return array_map(function (mixed $filter) use ($resource): array {
            if (! is_array($filter) || ! is_string($filter['field'] ?? null)) {
                $this->invalid('Each filter needs a field, an op and a value.');
            }
            $this->only($filter, ['field', 'op', 'value'], 'filter');

            $op = $filter['op'] ?? '=';
            $value = $filter['value'] ?? null;
            $needs = match ($op) {
                '=', '!=', 'in', 'null', 'not_null' => 'filter',
                '<', '<=', '>', '>=', 'between' => 'range',
                default => $this->invalid('op must be one of: = != in null not_null < <= > >= between.'),
            };

            if (! in_array($filter['field'], $resource->visible(), true)) {
                $this->fieldUnavailable($resource);
            }
            if (! $resource->allows($filter['field'], $needs)) {
                throw new GateException('operation_unavailable', "[{$filter['field']}] cannot be used with this operator. Describe the resource to see what each field allows.");
            }

            $isValid = match ($op) {
                'null', 'not_null' => $value === null,
                'in' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= self::MAX_VALUES
                    && array_filter($value, is_scalar(...)) === $value,
                'between' => is_array($value) && array_is_list($value) && count($value) === 2 && is_scalar($value[0]) && is_scalar($value[1]),
                default => is_scalar($value),
            };
            if (! $isValid) {
                $this->invalid("The value does not fit the operator [{$op}].");
            }

            return ['field' => $filter['field'], 'op' => $op, 'value' => is_array($value) ? array_map($this->text(...), $value) : $this->text($value)];
        }, $filters);
    }

    /** Values go in as text. A number compared with a text column would make MySQL match unrelated rows. */
    private function text(mixed $value): ?string
    {
        return $value === null ? null : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
    }

    /** @param  array{field: string, op: string, value: mixed}  $filter */
    private function apply(Builder $query, array $filter): void
    {
        match ($filter['op']) {
            'null' => $query->whereNull($filter['field']),
            'not_null' => $query->whereNotNull($filter['field']),
            'in' => $query->whereIn($filter['field'], $filter['value']),
            'between' => $query->whereBetween($filter['field'], $filter['value']),
            default => $query->where($filter['field'], $filter['op'], $filter['value']),
        };
    }

    /** @return list<array{0: string, 1: string}> */
    private function order(Resource $resource, mixed $order): array
    {
        if (! is_array($order) || ! array_is_list($order) || count($order) > 3) {
            $this->invalid('order_by must be a list of at most 3 items: {"field", "direction"}.');
        }

        return array_map(function (mixed $item) use ($resource): array {
            $direction = is_array($item) ? ($item['direction'] ?? 'asc') : null;

            if (! is_array($item) || ! is_string($item['field'] ?? null) || ! in_array($direction, ['asc', 'desc'], true)) {
                $this->invalid('Each order_by item needs a field and a direction: asc or desc.');
            }
            if (! $resource->allows($item['field'], 'sort')) {
                throw new GateException('operation_unavailable', 'That field cannot be sorted. Describe the resource to see what each field allows.');
            }

            return [$item['field'], $direction];
        }, $order);
    }

    /** @return array<string, array{resource: \ThirtyFourML\DbGate\Policy\Resource, select: list<string>, limit: int}> */
    private function includes(Investigation $investigation, Resource $resource, mixed $includes): array
    {
        if (! is_array($includes) || ! array_is_list($includes) || count($includes) > 3) {
            $this->invalid('include must be a list of at most 3 items: {"relation", "select", "limit"}.');
        }

        $result = [];
        foreach ($includes as $include) {
            if (! is_array($include) || ! is_string($include['relation'] ?? null)) {
                $this->invalid('Each include needs a relation.');
            }
            $this->only($include, ['relation', 'select', 'limit'], 'include');

            $limit = $include['limit'] ?? 10;
            if (! is_int($limit) || $limit < 1 || $limit > 50) {
                $this->invalid('An include limit must be between 1 and 50.');
            }

            $target = $this->related($investigation, $resource, $include['relation']);
            if (! isset($resource->fields[$resource->key])) {
                throw new GateException('relation_unavailable', 'Relations are not available from this resource.');
            }
            $result[$include['relation']] = ['resource' => $target, 'select' => $this->fields($target, $include['select'] ?? null), 'limit' => $limit];
        }

        return $result;
    }

    /** @param  array<string, mixed>  $input
     * @return list<string>|null
     */
    private function grouping(Resource $resource, array $input): ?array
    {
        if (! isset($input['aggregate'])) {
            return null;
        }

        $aggregate = $input['aggregate'];
        if (! is_array($aggregate) || ($aggregate['count'] ?? null) !== true) {
            $this->invalid('aggregate must be {"count": true, "group_by": [...]}.');
        }
        $this->only($aggregate, ['count', 'group_by'], 'aggregate');
        if (isset($input['select']) || isset($input['include']) || isset($input['order_by'])) {
            $this->invalid('aggregate cannot be combined with select, include or order_by.');
        }

        $group = $aggregate['group_by'] ?? [];
        if (! is_array($group) || ! array_is_list($group) || count($group) > 3) {
            $this->invalid('group_by must be a list of at most 3 fields.');
        }
        foreach ($group as $field) {
            if (! is_string($field) || ! $resource->allows($field, 'group')) {
                throw new GateException('operation_unavailable', 'A group_by field cannot be grouped. Describe the resource to see what each field allows.');
            }
        }

        return array_values(array_unique($group));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function only(array $input, array $allowed, string $what): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            $this->invalid("A {$what} may only contain: ".implode(', ', $allowed).'.');
        }
    }

    private function fieldUnavailable(Resource $resource): never
    {
        throw new GateException('field_unavailable', "[{$resource->name}] has no such field. Describe the resource to see its fields.");
    }

    private function invalid(string $hint): never
    {
        throw new GateException('invalid_request', $hint);
    }
}
