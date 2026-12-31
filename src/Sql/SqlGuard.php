<?php

namespace ThirtyFourML\DbGate\Sql;

use ThirtyFourML\DbGate\Exceptions\GateException;

/**
 * Checks an agent's SELECT, token by token. It accepts a small, unambiguous part of MySQL and refuses the rest.
 *
 * It is not the main barrier: the reader user can only SELECT the masked views, whatever the SQL says.
 */
class SqlGuard
{
    private const FORBIDDEN = [
        'INTO', 'OUTFILE', 'DUMPFILE', 'FOR', 'LOCK', 'SHARE', 'PROCEDURE', 'INSERT', 'UPDATE', 'DELETE', 'CALL', 'HANDLER',
        'LOAD', 'SET', 'RECURSIVE', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'GRANT', 'REVOKE', 'EXECUTE', 'PREPARE',
        'CURRENT_USER', 'CURRENT_ROLE', 'SESSION_USER', 'SYSTEM_USER', 'SQL_CALC_FOUND_ROWS', 'SQL_NO_CACHE', 'HIGH_PRIORITY',
    ];

    private const SYSTEM_SCHEMAS = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    /** Words that may stand before "(" without being a function. */
    private const BEFORE_PARENTHESIS = [
        'SELECT', 'DISTINCT', 'FROM', 'JOIN', 'ON', 'USING', 'WHERE', 'AND', 'OR', 'XOR', 'NOT', 'IN', 'EXISTS', 'ANY', 'ALL', 'SOME',
        'BETWEEN', 'LIKE', 'REGEXP', 'RLIKE', 'AS', 'OVER', 'BY', 'HAVING', 'UNION', 'INTERSECT', 'EXCEPT', 'CASE', 'WHEN', 'THEN',
        'ELSE', 'INTERVAL', 'DIV', 'MOD', 'IS', 'LATERAL', 'WITH',
    ];

    private const FUNCTIONS = [
        'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'GROUP_CONCAT', 'STDDEV', 'VARIANCE', 'ROW_NUMBER', 'RANK', 'DENSE_RANK', 'PERCENT_RANK',
        'NTILE', 'LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'IF', 'IFNULL', 'NULLIF', 'COALESCE', 'GREATEST', 'LEAST', 'CAST', 'CONVERT',
        'CHAR', 'DECIMAL', 'BINARY', 'ABS', 'CEIL', 'CEILING', 'FLOOR', 'ROUND', 'TRUNCATE', 'MOD', 'SIGN', 'CONCAT', 'CONCAT_WS', 'LOWER',
        'UPPER', 'LEFT', 'RIGHT', 'SUBSTRING', 'SUBSTR', 'SUBSTRING_INDEX', 'TRIM', 'LTRIM', 'RTRIM', 'REPLACE', 'LENGTH', 'CHAR_LENGTH',
        'LOCATE', 'INSTR', 'FIELD', 'FIND_IN_SET', 'NOW', 'CURDATE', 'CURTIME', 'CURRENT_DATE', 'CURRENT_TIMESTAMP', 'DATE', 'TIME', 'YEAR',
        'QUARTER', 'MONTH', 'WEEK', 'DAY', 'DAYOFWEEK', 'DAYOFMONTH', 'WEEKDAY', 'HOUR', 'MINUTE', 'SECOND', 'DAYNAME', 'MONTHNAME',
        'DATE_FORMAT', 'STR_TO_DATE', 'DATE_ADD', 'DATE_SUB', 'DATEDIFF', 'TIMESTAMPDIFF', 'TIMEDIFF', 'TIMESTAMPADD', 'LAST_DAY',
        'UNIX_TIMESTAMP', 'FROM_UNIXTIME', 'EXTRACT', 'TIME_TO_SEC', 'SEC_TO_TIME', 'MAKEDATE',
    ];

    private const MAX_LENGTH = 10000;

    private const MAX_LIMIT = 1000;

    /**
     * @param  list<string>  $views  the only gateway views this profile may name
     * @param  array<int, mixed>  $bindings
     * @return array{sql: string, shape: string, views: list<string>}
     */
    public function check(string $sql, array $bindings, array $views, string $prefix): array
    {
        $tokens = $this->tokens($sql);
        $first = $tokens[0] ?? null;

        if ($first === null || $first[0] !== 'word' || ! in_array(strtoupper($first[1]), ['SELECT', 'WITH'], true)) {
            $this->refuse('Start with SELECT, or WITH ... SELECT.');
        }

        $used = [];
        $placeholders = 0;

        foreach ($tokens as $i => [$type, $text]) {
            $next = $tokens[$i + 1] ?? [null, null];
            $previous = $tokens[$i - 1] ?? [null, null];
            $afterDot = $previous === ['symbol', '.'];
            $beforeParenthesis = $next === ['symbol', '('];

            if ($type === 'number' && $next === ['symbol', '.']) {
                $this->refuse('Write numbers without a trailing dot.'); // MySQL would read "1." as one number
            }

            if ($type === 'placeholder') {
                $placeholders++;

                continue;
            }
            if ($type !== 'word' && $type !== 'quoted') {
                continue;
            }

            $upper = strtoupper($text);
            $lower = strtolower($text);

            if (in_array($lower, self::SYSTEM_SCHEMAS, true)) {
                $this->refuse('System tables are not available.');
            }

            if (str_starts_with($lower, strtolower($prefix).'_')) {
                // "other_database.dbg_support_orders" would leave the tenant, so no qualifier is allowed.
                if ($afterDot) {
                    $this->refuse('Use the view name alone, without a database name.');
                }
                if (! in_array($text, $views, true)) {
                    $this->refuse('That view is not available. Call the schema for the exact names.');
                }
                $used[$text] = $text;
            }

            if ($type === 'quoted') {
                if ($beforeParenthesis && ! $this->isCteWithColumns($tokens, $i)) {
                    $this->refuse('Do not quote function names.');
                }

                continue;
            }

            if (! $afterDot) {
                if (in_array($upper, self::FORBIDDEN, true) && ! ($upper === 'TRUNCATE' && $beforeParenthesis)) {
                    $this->refuse("{$upper} is not allowed. Only plain reads are.");
                }
                if ($upper === 'LIMIT') {
                    $this->checkLimit(array_slice($tokens, $i + 1, 3));
                }
            }

            if ($beforeParenthesis && ! in_array($upper, self::BEFORE_PARENTHESIS, true) && ! $this->isCteWithColumns($tokens, $i)
                && ($afterDot || ! in_array($upper, self::FUNCTIONS, true))) {
                $this->refuse(preg_match('/^\w{1,40}$/', $upper) ? "The function {$upper} is not allowed." : 'That function is not allowed.');
            }
        }

        if ($used === []) {
            $this->refuse('Read from at least one view listed in the schema.');
        }
        if (! array_is_list($bindings) || $placeholders !== count($bindings)) {
            $this->refuse('The number of ? placeholders and bindings must match.');
        }
        foreach ($bindings as $binding) {
            if ($binding !== null && ! is_scalar($binding)) {
                $this->refuse('Bindings must be simple values.');
            }
        }

        return [
            'sql' => rtrim(trim($sql), "; \t\n\r"),
            'shape' => implode(' ', array_map(fn (array $t): string => in_array($t[0], ['string', 'number'], true) ? '?' : $t[1], $tokens)),
            'views' => array_values($used),
        ];
    }

    /**
     * "WITH name (a, b) AS (": looks like a function call, but is not one. Only plain names may stand in the brackets.
     *
     * @param  list<array{0: string, 1: string}>  $tokens
     */
    private function isCteWithColumns(array $tokens, int $i): bool
    {
        if (strtoupper($tokens[$i - 1][1] ?? '') !== 'WITH' && ($tokens[$i - 1] ?? null) !== ['symbol', ',']) {
            return false;
        }

        $end = $i + 2;
        while (in_array($tokens[$end][0] ?? null, ['word', 'quoted'], true) || ($tokens[$end] ?? null) === ['symbol', ',']) {
            $end++;
        }

        return ($tokens[$end] ?? null) === ['symbol', ')']
            && strtoupper($tokens[$end + 1][1] ?? '') === 'AS'
            && ($tokens[$end + 2] ?? null) === ['symbol', '('];
    }

    /** @param  list<array{0: string, 1: string}>  $after */
    private function checkLimit(array $after): void
    {
        $isNumber = fn (int $i): bool => ($after[$i][0] ?? null) === 'number' && ctype_digit($after[$i][1]);

        if (! $isNumber(0)) {
            $this->refuse('Write LIMIT as a plain number.');
        }

        $count = 0; // "LIMIT count" and "LIMIT count OFFSET n", or "LIMIT offset, count"
        if (($after[1][1] ?? null) === ',') {
            $count = 2;
            if (! $isNumber(2)) {
                $this->refuse('Write LIMIT as a plain number.');
            }
        }
        if (strlen($after[$count][1]) > 6 || (int) $after[$count][1] > self::MAX_LIMIT) {
            $this->refuse('LIMIT may not be more than '.self::MAX_LIMIT.'.');
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private function tokens(string $sql): array
    {
        $sql = trim($sql);

        if (strlen($sql) > self::MAX_LENGTH) {
            $this->refuse('The query is too long.');
        }
        if (! mb_check_encoding($sql, 'UTF-8') || str_contains($sql, "\0")) {
            $this->refuse('The query must be valid UTF-8 text.');
        }

        $sql = preg_replace('/;\s*$/', '', $sql);
        $tokens = [];
        $offset = 0;

        while ($offset < strlen($sql)) {
            if (preg_match('/\G\s+/', $sql, $m, 0, $offset)) {
                $offset += strlen($m[0]);

                continue;
            }
            if (preg_match('/\G(?:--|#|\/\*)/', $sql, $m, 0, $offset)) {
                $this->refuse('Remove comments from the query.');
            }

            // No backslashes in strings and no double quotes: their meaning depends on server settings.
            $type = match (1) {
                preg_match("/\\G'(?:[^'\\\\]|'')*'/", $sql, $m, 0, $offset) => 'string',
                preg_match('/\G`[^`]+`/', $sql, $m, 0, $offset) => 'quoted',
                preg_match('/\G(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?|\.\d+)(?![\w$])/i', $sql, $m, 0, $offset) => 'number',
                preg_match('/\G[A-Za-z_][A-Za-z0-9_]*(?![\w$\x80-\xff])/', $sql, $m, 0, $offset) => 'word',
                preg_match('/\G\?/', $sql, $m, 0, $offset) => 'placeholder',
                preg_match('/\G(?:<=>|<=|>=|<>|!=|&&|\|\||->>|->|[-+*\/%=<>(),.!])/', $sql, $m, 0, $offset) => 'symbol',
                default => $this->refuse($this->hint($sql[$offset])),
            };

            $tokens[] = [$type, $type === 'quoted' ? substr($m[0], 1, -1) : $m[0]];
            $offset += strlen($m[0]);
        }

        return $tokens;
    }

    private function hint(string $character): string
    {
        return match ($character) {
            '"' => 'Use single quotes for text.',
            "'" => 'A text value is not closed, or contains a backslash. Pass it as a binding instead.',
            ';' => 'Send one statement at a time.',
            '@', ':' => 'Variables and named placeholders are not allowed. Use ? with bindings.',
            default => 'The query contains a character that is not allowed.',
        };
    }

    private function refuse(string $hint): never
    {
        throw new GateException('sql_refused', $hint);
    }
}
