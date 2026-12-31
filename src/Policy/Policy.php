<?php

namespace ThirtyFourML\DbGate\Policy;

use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Exceptions\PolicyException;

/** Turns config/db-gate.php into resources, view SQL and grants. Anything unlisted does not exist. */
class Policy
{
    public const TENANT_FIELD = 'gate_tenant';

    private const RULES = ['clear', 'partial', 'hidden', 'internal'];

    private const OPERATIONS = ['filter', 'range', 'sort', 'group'];

    private const MASKS = ['initial', 'last2', 'last4', 'email_domain', 'year'];

    /** @var array<string, array<string, \ThirtyFourML\DbGate\Policy\Resource>> */
    private array $compiled = [];

    /** @param  array<string, mixed>  $config */
    public function __construct(private readonly array $config) {}

    /** @return list<string> */
    public function profiles(): array
    {
        return array_keys($this->config['profiles'] ?? []);
    }

    /** @return array<string, mixed> */
    public function profile(string $name): array
    {
        return $this->config['profiles'][$name]
            ?? throw new GateException('unknown_profile', 'This profile does not exist.', 403);
    }

    public function limit(string $profile, string $name): int
    {
        return (int) ($this->profile($profile)['limits'][$name]
            ?? throw new PolicyException("Profile [{$profile}] has no [{$name}] limit."));
    }

    /** @return array<string, \ThirtyFourML\DbGate\Policy\Resource> */
    public function resources(string $profile): array
    {
        return $this->compiled[$profile] ??= $this->compile($profile);
    }

    public function resource(string $profile, string $name): Resource
    {
        return $this->resources($profile)[$name]
            ?? throw new GateException('resource_unavailable', 'This resource is not available. Call the schema to see the ones that are.');
    }

    public function versionView(string $profile): string
    {
        return $this->prefix()."_{$profile}__version";
    }

    public function prefix(): string
    {
        return $this->config['database']['view_prefix'] ?? 'dbg';
    }

    /** Changes when any view, relation or permission of the profile changes. */
    public function version(string $profile): string
    {
        // Descriptions are left out: better wording must not close investigations or need new views.
        $resources = array_map(fn (Resource $r): array => [
            ...array_diff_key(get_object_vars($r), ['description' => 1]),
            'fields' => array_map(fn (array $field): array => array_diff_key($field, ['description' => 1, 'values' => 1]), $r->fields),
            'relations' => array_map(fn (array $relation): array => array_diff_key($relation, ['description' => 1]), $r->relations),
        ], $this->resources($profile));

        return substr(hash('sha256', json_encode([$resources, $this->profile($profile)['scope'], $this->profile($profile)['sql'] ?? false], JSON_THROW_ON_ERROR)), 0, 12);
    }

    /** @return array<string, string> view name => CREATE statement. The version view comes last on purpose. */
    public function views(string $profile): array
    {
        $statements = [];

        foreach ($this->resources($profile) as $resource) {
            $columns = [];
            foreach ($resource->fields as $name => $field) {
                $columns[] = $this->expression($field).' AS '.$this->quote($name);
            }
            if ($resource->tenantColumn !== null) {
                $columns[] = $this->quote($resource->tenantColumn).' AS '.$this->quote(self::TENANT_FIELD);
            }

            $where = array_map(
                fn (string $column, mixed $value): string => $this->quote($column).' = '.$this->literal($value),
                array_keys($resource->where), $resource->where,
            );
            if ($resource->softDeletes) {
                $where[] = '`deleted_at` IS NULL';
            }

            $statements[$resource->view] = $this->create($resource->view)
                .' SELECT '.implode(', ', $columns)
                .' FROM '.$this->quote($resource->table)
                .($where === [] ? '' : ' WHERE '.implode(' AND ', $where));
        }

        $version = $this->versionView($profile);
        $statements[$version] = $this->create($version)." SELECT '{$this->version($profile)}' AS `version`";

        return $statements;
    }

    private function create(string $view): string
    {
        $definer = $this->config['database']['definer'] ?? null;

        if ($definer !== null) {
            if (! preg_match('/^([\w.-]+)@([\w.%-]+)$/', $definer, $parts)) {
                throw new PolicyException('database.definer must look like user@host.');
            }
            $definer = "DEFINER = '{$parts[1]}'@'{$parts[2]}' ";
        }

        return 'CREATE OR REPLACE '.$definer.'SQL SECURITY DEFINER VIEW '.$this->quote($view).' AS';
    }

    /** @param  array{column: string, rule: string, mask: ?string}  $field */
    private function expression(array $field): string
    {
        $column = $this->quote($field['column']);
        $tail = fn (int $n): string => "CASE WHEN {$column} IS NULL THEN NULL WHEN CHAR_LENGTH({$column}) >= ".($n * 3)
            ." THEN CONCAT('***', RIGHT({$column}, {$n})) ELSE '***' END";

        return match (true) {
            $field['rule'] === 'hidden' => "'[hidden]'",
            $field['rule'] !== 'partial' => $column,
            $field['mask'] === 'initial' => "CASE WHEN {$column} IS NULL THEN NULL ELSE CONCAT(LEFT({$column}, 1), '***') END",
            $field['mask'] === 'last2' => $tail(2),
            $field['mask'] === 'last4' => $tail(4),
            $field['mask'] === 'email_domain' => "CASE WHEN {$column} IS NULL THEN NULL WHEN LOCATE('@', {$column}) > 0 THEN CONCAT('***@', SUBSTRING_INDEX({$column}, '@', -1)) ELSE '***' END",
            $field['mask'] === 'year' => "YEAR({$column})",
            default => throw new PolicyException('Unknown mask.'),
        };
    }

    /** @return array<string, \ThirtyFourML\DbGate\Policy\Resource> */
    private function compile(string $profile): array
    {
        $isSql = (bool) ($this->profile($profile)['sql'] ?? false);
        $scope = $this->profile($profile)['scope'] ?? null;
        $this->name($profile, 'profile');

        if (! in_array($scope, ['record', 'tenant'], true)) {
            throw new PolicyException("Profile [{$profile}] needs a scope: record or tenant.");
        }
        if ($isSql && $scope === 'record') {
            throw new PolicyException("Profile [{$profile}] cannot use raw SQL with record scope: SQL can read every row of a view.");
        }

        $resources = [];

        foreach ($this->config['resources'] ?? [] as $name => $definition) {
            $this->name($name, 'resource');

            if (isset($definition['profiles']) && ! in_array($profile, $definition['profiles'], true)) {
                continue;
            }
            if ($isSql && isset($definition['tenant_column'])) {
                throw new PolicyException("Resource [{$name}] shares its table between tenants, so raw SQL profiles cannot include it. Limit it with 'profiles'.");
            }

            $fields = [];
            foreach ($definition['fields'] ?? [] as $field => $rule) {
                $fields[$field] = $this->field($name, $field, is_string($rule) ? ['rule' => $rule] : $rule);
            }
            if ($isSql) {
                // SQL can combine and filter anything in a view, so only fully clear fields belong there.
                $fields = array_filter($fields, fn (array $field): bool => $field['rule'] === 'clear');
            }
            if ($fields === []) {
                continue;
            }

            $view = $this->prefix()."_{$profile}_{$name}";
            if (strlen($view) > 64) {
                throw new PolicyException("View name [{$view}] is longer than 64 characters.");
            }

            $resources[$name] = new Resource(
                $name, $view, $definition['table'] ?? $name, $definition['key'] ?? 'id',
                (bool) ($definition['root'] ?? false), $definition['description'] ?? null, $fields,
                $definition['relations'] ?? [], $definition['where'] ?? [], (bool) ($definition['soft_deletes'] ?? false),
                $definition['tenant_column'] ?? null,
            );

            if (! $isSql && ! isset($fields[$resources[$name]->key])) {
                throw new PolicyException("Resource [{$name}] must list its key [{$resources[$name]->key}]. Use 'internal' to keep it private.");
            }
        }

        return array_map(fn (Resource $r): Resource => $this->withRelations($r, $resources, $isSql), $resources);
    }

    /** @param  array<string, \ThirtyFourML\DbGate\Policy\Resource>  $resources */
    private function withRelations(Resource $resource, array $resources, bool $isSql): Resource
    {
        $relations = [];

        foreach ($resource->relations as $name => $relation) {
            $this->name($name, 'relation');
            $target = $resources[$relation['resource']] ?? null;

            if ($target === null) {
                if (! isset($this->config['resources'][$relation['resource']])) {
                    throw new PolicyException("Relation [{$resource->name}.{$name}] points to an unknown resource.");
                }

                continue; // not part of this profile
            }
            if (! $this->joinable($resource, $relation['local']) || ! $this->joinable($target, $relation['foreign'])) {
                if ($isSql) {
                    continue; // the join column is not clear, so this profile cannot use it
                }
                throw new PolicyException("Relation [{$resource->name}.{$name}] needs both join columns listed as clear or internal.");
            }

            $relations[$name] = $relation + ['description' => null];
        }

        return new Resource(...array_merge(get_object_vars($resource), ['relations' => $relations]));
    }

    private function joinable(Resource $resource, string $field): bool
    {
        return in_array($resource->fields[$field]['rule'] ?? null, ['clear', 'internal'], true);
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array{column: string, rule: string, mask: ?string, allow: list<string>, description: ?string, values: array<int|string, string>}
     */
    private function field(string $resource, string $name, array $rule): array
    {
        $this->name($name, 'field');
        $where = "Field [{$resource}.{$name}]";

        if ($name === self::TENANT_FIELD) {
            throw new PolicyException("{$where} uses a reserved name.");
        }
        if (! in_array($rule['rule'] ?? null, self::RULES, true)) {
            throw new PolicyException("{$where} needs a rule: ".implode(', ', self::RULES).'.');
        }
        if ($rule['rule'] === 'partial' && ! in_array($rule['mask'] ?? null, self::MASKS, true)) {
            throw new PolicyException("{$where} needs a mask: ".implode(', ', self::MASKS).'.');
        }
        if (array_diff($rule['allow'] ?? [], self::OPERATIONS) !== []) {
            throw new PolicyException("{$where} allows an unknown operation. Use: ".implode(', ', self::OPERATIONS).'.');
        }
        if ($rule['rule'] !== 'clear' && ($rule['allow'] ?? []) !== []) {
            throw new PolicyException("{$where} is not clear, so it cannot be filtered, sorted or grouped.");
        }

        return [
            'column' => $rule['column'] ?? $name,
            'rule' => $rule['rule'],
            'mask' => $rule['rule'] === 'partial' ? $rule['mask'] : null,
            'allow' => array_values($rule['allow'] ?? []),
            'description' => $rule['description'] ?? null,
            'values' => $rule['values'] ?? [],
        ];
    }

    private function name(string $name, string $kind): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw new PolicyException("The {$kind} name [{$name}] may only use a-z, 0-9 and _, starting with a letter.");
        }
    }

    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }

    private function literal(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_string($value) => "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'",
            default => throw new PolicyException("A resource 'where' value must be a string, a whole number or a boolean."),
        };
    }
}
