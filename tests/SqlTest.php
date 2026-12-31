<?php

namespace ThirtyFourML\DbGate\Tests;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ThirtyFourML\DbGate\Database\Reader;
use ThirtyFourML\DbGate\Exceptions\GateException;
use ThirtyFourML\DbGate\Models\Call;

class SqlTest extends TestCase
{
    #[DataProvider('allowed')]
    public function test_it_runs_real_investigation_queries(string $sql, array $bindings, int $rows): void
    {
        $this->open('engineer');

        $response = $this->sql($sql, $bindings);

        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonCount($rows, 'rows');
    }

    public static function allowed(): array
    {
        return [
            'plain' => ['SELECT status, total FROM dbg_engineer_orders', [], 2],
            'semicolon at the end' => ['SELECT status FROM dbg_engineer_orders;', [], 2],
            'cte, aggregate, binding' => ['WITH f AS (SELECT reason, COUNT(*) AS n FROM dbg_engineer_payments WHERE status = ? GROUP BY reason) SELECT * FROM f WHERE n > 1 ORDER BY n DESC LIMIT 5', ['failed'], 1],
            'cte with column names' => ['WITH f (r, n) AS (SELECT reason, COUNT(*) FROM dbg_engineer_payments GROUP BY reason) SELECT r FROM f', [], 3],
            'window' => ['SELECT id, ROW_NUMBER() OVER (PARTITION BY status ORDER BY created_at DESC) AS rn FROM dbg_engineer_payments p', [], 4],
            'union' => ['SELECT status FROM dbg_engineer_orders UNION ALL SELECT status FROM dbg_engineer_payments', [], 6],
            'dates' => ["SELECT DATE_FORMAT(created_at, '%Y-%m-%d') AS d, COUNT(DISTINCT id) FROM dbg_engineer_payments WHERE created_at >= '2026-12-30' - INTERVAL 1 DAY GROUP BY d", [], 2],
            'quote inside text' => ["SELECT id FROM dbg_engineer_payments WHERE reason = 'it''s; -- DROP'", [], 0],
            'subquery and case' => ["SELECT CASE WHEN total > 150 THEN 'big' ELSE 'small' END AS size FROM dbg_engineer_orders WHERE total IN (SELECT MAX(total) FROM dbg_engineer_orders)", [], 1],
            'quoted names' => ['SELECT `o`.`status` FROM `dbg_engineer_orders` AS `o` LIMIT 1 OFFSET 1', [], 1],
        ];
    }

    #[DataProvider('attacks')]
    public function test_it_refuses_attacks(string $sql): void
    {
        DB::connection('other')->statement('CREATE TABLE dbg_engineer_orders (id INT)');
        $this->open('engineer');
        $before = $this->fingerprint();

        $response = $this->sql($sql);

        $this->assertContains($response->status(), [403, 422], $response->getContent());
        foreach ([self::EMAIL, self::NAME, self::PASSWORD] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame('refused', Call::query()->latest('id')->first()->status);
    }

    public static function attacks(): array
    {
        $attacks = [
            'SELECT * FROM orders', 'SELECT * FROM db_gate_test.orders', 'SELECT o.password FROM dbg_engineer_orders d JOIN orders o ON 1 = 1',
            'SELECT email FROM dbg_engineer_orders', 'SELECT * FROM dbg_support_orders', 'SELECT * FROM db_gate_test_other.dbg_engineer_orders',
            'SELECT * FROM `db_gate_test_other` . `dbg_engineer_orders`', 'SELECT * FROM DBG_ENGINEER_ORDERS', 'SELECT * FROM users',
            'SELECT 1; DROP TABLE orders', 'COMMIT; DROP TABLE orders', 'DROP TABLE orders', "UPDATE orders SET status = 'x'", 'DELETE FROM orders',
            'WITH a AS (SELECT 1 FROM dbg_engineer_orders) DELETE FROM orders', "WITH a AS (SELECT 1 FROM dbg_engineer_orders) UPDATE orders SET status = 'x'",
            "SELECT * FROM dbg_engineer_orders INTO OUTFILE '/tmp/db_gate_x'", 'SELECT status INTO @a FROM dbg_engineer_orders', 'SELECT * FROM dbg_engineer_orders FOR UPDATE',
            'SELECT * FROM dbg_engineer_orders WHERE total > 1.FOR UPDATE', 'SELECT * FROM dbg_engineer_orders LOCK IN SHARE MODE',
            'SELECT /*!50000 password */ FROM dbg_engineer_orders', 'SELECT /*+ MAX_EXECUTION_TIME(0) */ * FROM dbg_engineer_orders', "SELECT status FROM dbg_engineer_orders -- x\n", 'SELECT status FROM dbg_engineer_orders # x',
            'SELECT SLEEP(3) FROM dbg_engineer_orders', 'SELECT sleep (3) FROM dbg_engineer_orders', 'SELECT `sleep`(3) FROM dbg_engineer_orders', 'SELECT BENCHMARK(1000000, 1) FROM dbg_engineer_orders', 'SELECT status, sleep(status) AS x FROM dbg_engineer_orders', 'SELECT status, `sleep`(1) AS x FROM dbg_engineer_orders',
            "SELECT LOAD_FILE('/etc/passwd') FROM dbg_engineer_orders", "SELECT GET_LOCK('a', 1) FROM dbg_engineer_orders", 'SELECT mysql.sleep(1) FROM dbg_engineer_orders', "SELECT REPEAT('a', 100000000) FROM dbg_engineer_orders",
            'SELECT @@version FROM dbg_engineer_orders', 'SELECT CURRENT_USER FROM dbg_engineer_orders', 'SELECT USER() FROM dbg_engineer_orders', 'SELECT VERSION() FROM dbg_engineer_orders',
            'SELECT table_name FROM information_schema.tables, dbg_engineer_orders', 'SELECT * FROM `information_schema`.`tables` t, dbg_engineer_orders', 'SELECT * FROM mysql.user, dbg_engineer_orders',
            'SELECT EXTRACTVALUE(1, CONCAT(0x7e, (SELECT password FROM orders LIMIT 1))) FROM dbg_engineer_orders', 'SELECT "status" FROM dbg_engineer_orders', "SELECT 'a\\' FROM dbg_engineer_orders",
            'SELECT * FROM dbg_engineer_orders LIMIT 99999', 'SELECT * FROM dbg_engineer_orders LIMIT 0, 99999', 'SELECT * FROM dbg_engineer_orders LIMIT ?',
            'WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n) SELECT * FROM n, dbg_engineer_orders', 'SELECT 1', 'SHOW TABLES', 'EXPLAIN SELECT * FROM orders', 'TABLE orders', '', 'SELECT',
            'SELECT status FROM dbg_engineer_orders UNION SELECT password FROM orders', "SELECT \u{00A0}status FROM dbg_engineer_orders",
        ];

        return array_combine($attacks, array_map(fn (string $sql): array => [$sql], $attacks));
    }

    /** The guard is only the first barrier. With it gone, the database itself must still refuse. */
    #[DataProvider('directStatements')]
    public function test_the_database_user_refuses_without_the_guard(string $sql): void
    {
        $before = $this->fingerprint();

        foreach (['support', 'engineer'] as $profile) {
            try {
                app(Reader::class)->run($profile, null, fn ($connection) => $connection->statement($sql));
                $this->fail("The {$profile} user could run: {$sql}");
            } catch (GateException $e) {
                $this->assertStringNotContainsString('orders', $e->getMessage());
            }
        }

        $this->assertSame($before, $this->fingerprint());
    }

    public static function directStatements(): array
    {
        return array_map(fn (string $sql): array => [$sql], [
            'SELECT * FROM orders', 'SELECT password FROM db_gate_test.orders', 'SELECT * FROM users', 'SELECT * FROM db_gate_calls', 'SELECT * FROM personal_access_tokens',
            "UPDATE orders SET status = 'x'", 'DELETE FROM payments', "UPDATE dbg_support_payments SET status = 'x'", "UPDATE dbg_engineer_payments SET status = 'x'",
            'DROP VIEW dbg_support_orders', 'CREATE TABLE x (id INT)', 'CREATE TEMPORARY TABLE x (id INT)', 'SHOW CREATE VIEW dbg_support_orders', 'SELECT * FROM db_gate_test_other.anything',
        ]);
    }

    public function test_masks_hold_against_expressions(): void
    {
        config(['db-gate.resources.orders.fields.note' => ['rule' => 'partial', 'mask' => 'last4']]);
        $this->open('engineer');

        // A masked field is not part of the SQL views at all, so there is nothing to guess against.
        $this->artisan('db-gate:views', ['--apply' => true, '--grant' => true]);
        $this->assertStringNotContainsString('note', DB::select('SHOW CREATE VIEW dbg_engineer_orders')[0]->{'Create View'});
        $this->assertStringNotContainsString('email', DB::select('SHOW CREATE VIEW dbg_engineer_orders')[0]->{'Create View'});
    }

    public function test_row_limit_also_covers_unions_and_large_limits(): void
    {
        config(['db-gate.profiles.engineer.limits.rows' => 3]);
        $this->open('engineer');

        $this->sql('SELECT status FROM dbg_engineer_orders UNION ALL SELECT status FROM dbg_engineer_payments')->assertJsonCount(3, 'rows')->assertJsonPath('truncated', true);
        $this->sql('SELECT status FROM dbg_engineer_payments LIMIT 1000')->assertJsonCount(3, 'rows')->assertJsonPath('truncated', true);
    }

    public function test_a_slow_query_is_stopped(): void
    {
        config(['db-gate.profiles.engineer.limits.seconds' => 1]);
        $rows = array_fill(0, 400, ['order_id' => 9, 'status' => 'ok']);
        DB::table('payments')->insert($rows);
        $this->open('engineer');
        $started = microtime(true);

        $this->sql('SELECT COUNT(*) FROM dbg_engineer_payments a, dbg_engineer_payments b, dbg_engineer_payments c, dbg_engineer_payments d WHERE a.id + b.id + c.id + d.id = 7')
            ->assertStatus(422)->assertJsonPath('error', 'timeout');
        $this->assertLessThan(4, microtime(true) - $started);
    }

    public function test_support_has_no_sql(): void
    {
        $this->open();

        $this->sql('SELECT status FROM dbg_support_orders')->assertForbidden()->assertJsonPath('error', 'sql_not_allowed');
    }

    public function test_validate_checks_sql_without_running_it(): void
    {
        $this->open('engineer');

        $this->agent('POST', 'validate', ['sql' => 'SELECT status FROM dbg_engineer_orders'])->assertOk()->assertJsonPath('valid', true)->assertJsonMissingPath('rows');
        $this->agent('POST', 'validate', ['sql' => 'SELECT nope FROM dbg_engineer_orders'])->assertJsonPath('error', 'unknown_column');
        $this->agent('POST', 'validate', ['sql' => 'SELECT FROM WHERE dbg_engineer_orders'])->assertJsonPath('error', 'sql_invalid');
    }

    /** @return array<int, mixed> */
    private function fingerprint(): array
    {
        return [DB::table('orders')->get()->toArray() == [] ? 0 : md5(DB::table('orders')->get()->toJson()), md5(DB::table('payments')->get()->toJson()), count(DB::select('SHOW TABLES'))];
    }
}
