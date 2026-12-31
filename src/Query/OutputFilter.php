<?php

namespace ThirtyFourML\DbGate\Query;

/** Shortens long cells, hides text that still looks sensitive, and keeps the response within its size. */
class OutputFilter
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, suppressed: int, truncated: bool}
     */
    public function clean(array $rows, int $maxCell, int $maxBytes): array
    {
        $suppressed = 0;
        $truncated = false;

        array_walk_recursive($rows, function (mixed &$value, string|int $name) use (&$suppressed, &$truncated, $maxCell): void {
            if (! is_string($value)) {
                return;
            }
            if (! mb_check_encoding($value, 'UTF-8')) {
                $value = '[binary]';

                return;
            }
            foreach (config('db-gate.suppress', []) as $label => $pattern) {
                if (preg_match($pattern, $value) !== 0) { // 1 = found, false = pattern failed: hide in both cases
                    $value = "[suppressed: {$label}]";
                    $suppressed++;

                    return;
                }
            }
            if (strlen($value) > $maxCell) {
                $value = mb_strcut($value, 0, $maxCell, 'UTF-8').'...';
                $truncated = true;
            }
        });

        $bytes = 0;
        foreach ($rows as $i => $row) {
            $bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR)) + 1;
            if ($bytes > $maxBytes) {
                return ['rows' => array_slice($rows, 0, $i), 'suppressed' => $suppressed, 'truncated' => true];
            }
        }

        return ['rows' => array_values($rows), 'suppressed' => $suppressed, 'truncated' => $truncated];
    }
}
