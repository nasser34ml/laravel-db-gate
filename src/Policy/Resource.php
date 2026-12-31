<?php

namespace ThirtyFourML\DbGate\Policy;

/** One table as one profile sees it. */
final class Resource
{
    /**
     * @param  array<string, array{column: string, rule: string, mask: ?string, allow: list<string>, description: ?string, values: array<int|string, string>}>  $fields
     * @param  array<string, array{resource: string, local: string, foreign: string, description: ?string}>  $relations
     * @param  array<string, scalar>  $where
     */
    public function __construct(
        public readonly string $name,
        public readonly string $view,
        public readonly string $table,
        public readonly string $key,
        public readonly bool $root,
        public readonly ?string $description,
        public readonly array $fields,
        public readonly array $relations,
        public readonly array $where,
        public readonly bool $softDeletes,
        public readonly ?string $tenantColumn,
    ) {}

    /** @return list<string> */
    public function visible(): array
    {
        return array_keys(array_filter($this->fields, fn (array $field): bool => $field['rule'] !== 'internal'));
    }

    public function allows(string $field, string $operation): bool
    {
        return isset($this->fields[$field])
            && $this->fields[$field]['rule'] === 'clear'
            && in_array($operation, $this->fields[$field]['allow'], true);
    }
}
