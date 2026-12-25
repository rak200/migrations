<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Tests\Fixtures\Statements;

use function array_filter;

/**
 * What the statements that the rule refuses take away, and that the others take nothing.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers do; what the rule says of it is the unit suite's
#[Group('database')]
final class DropGuardTest extends DatabaseTestCase
{
    /** What the statements are about. On PostgreSQL it is in a transaction, which ends with the connection. */
    private const array SETUP = [
        'mariadb' => [
            'CREATE TABLE rule_plans (id INT PRIMARY KEY)',
            <<<'SQL'
                CREATE TABLE rule_orders (
                    id INT PRIMARY KEY, plan_id INT, total INT, note VARCHAR(50) DEFAULT 'a', `index` INT, period INT,
                    starts DATE NOT NULL DEFAULT '2026-01-01', ends DATE NOT NULL DEFAULT '2026-12-31',
                    INDEX rule_note (note), PERIOD FOR rule_period (starts, ends),
                    CONSTRAINT rule_plan FOREIGN KEY (plan_id) REFERENCES rule_plans (id), CONSTRAINT rule_total CHECK (total > 0)
                )
                SQL,
            'INSERT INTO rule_orders (id, total) VALUES (1, 5), (2, 9)',
            'CREATE TABLE rule_logs (id INT) PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (2), PARTITION p1 VALUES LESS THAN MAXVALUE)',
            'INSERT INTO rule_logs VALUES (1), (2)',
            'CREATE TABLE rule_history (id INT) WITH SYSTEM VERSIONING',
            'INSERT INTO rule_history VALUES (1)',
            'UPDATE rule_history SET id = 2',
            'CREATE TEMPORARY TABLE rule_scratch (id INT)',
            'CREATE VIEW rule_view AS SELECT id FROM rule_orders',
            'CREATE TRIGGER rule_trigger BEFORE INSERT ON rule_orders FOR EACH ROW SET NEW.total = 1',
            'CREATE FUNCTION rule_function() RETURNS INT RETURN 1',
            'CREATE SEQUENCE rule_sequence',
        ],
        'pgsql' => [
            'BEGIN',
            'CREATE SCHEMA rule',
            'CREATE SCHEMA rule_other CREATE TABLE rule_kept (id int)',
            'SET LOCAL search_path = rule',
            "CREATE TYPE rule_mood AS ENUM ('ok')",
            "CREATE TYPE rule_unused AS ENUM ('ok')",
            'CREATE DOMAIN rule_positive AS int',
            'CREATE COLLATION rule_alphabet FROM "C"',
            'CREATE TABLE rule_plans (id int PRIMARY KEY)',
            <<<'SQL'
                CREATE TABLE rule_orders (
                    id int PRIMARY KEY, plan_id int CONSTRAINT rule_plan REFERENCES rule_plans,
                    total int CONSTRAINT rule_total CHECK (total > 0), note text NOT NULL DEFAULT 'a',
                    key int, partition int, mood rule_mood, amount rule_positive, code text COLLATE rule_alphabet
                )
                SQL,
            'INSERT INTO rule_orders (id, total) VALUES (1, 5), (2, 9)',
            'CREATE INDEX rule_note ON rule_orders (note)',
            'CREATE TABLE rule_logs (id int)',
            'INSERT INTO rule_logs VALUES (1), (2)',
            'CREATE VIEW rule_view AS SELECT id FROM rule_orders',
            'CREATE FUNCTION rule_function() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END $$',
            'CREATE TRIGGER rule_trigger BEFORE INSERT ON rule_orders FOR EACH ROW EXECUTE FUNCTION rule_function()',
            'CREATE PUBLICATION rule_publication FOR TABLE rule_orders, rule_plans',
        ],
    ];

    /** MariaDB cannot undo it, so it is removed before a case and after it. */
    private const array CLEANUP = [
        'mariadb' => [
            'DROP VIEW IF EXISTS rule_view',
            'DROP TABLE IF EXISTS rule_orders, rule_plans, rule_logs, rule_history, rule_new',
            'DROP FUNCTION IF EXISTS rule_function',
            'DROP SEQUENCE IF EXISTS rule_sequence',
        ],
        'pgsql' => ['ROLLBACK'],
    ];

    #[DataProviderExternal(Statements::class, 'refused')]
    public function testWhatIsRefusedTakesSomethingAway(Engine $engine, string $sql, string $instead): void
    {
        $this->assertNotSame([], $this->lost($engine, $sql), "It takes nothing away, and is refused with: {$instead}.");
    }

    #[DataProviderExternal(Statements::class, 'allowed')]
    public function testWhatPassesTakesNothingAway(Engine $engine, string $sql): void
    {
        $this->assertSame([], $this->lost($engine, $sql));
    }

    /** @return array<string, int> the columns that a statement removes, or takes rows from, and the rows each had */
    private function lost(Engine $engine, string $sql): array
    {
        $pdo = $this->connect($engine);

        try {
            foreach ([...self::CLEANUP[$engine->value], ...self::SETUP[$engine->value]] as $statement) {
                $pdo->exec($statement);
            }

            $before = $this->columns($pdo);
            $statement = $pdo->prepare($sql);
            $statement->execute();
            $statement->closeCursor();
            $after = $this->columns($pdo);
        } finally {
            foreach (self::CLEANUP[$engine->value] as $statement) {
                $pdo->exec($statement);
            }
        }

        return array_filter($before, static fn (int $rows, string $column): bool => ($after[$column] ?? -1) < $rows, \ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, int> the columns there are, and how many rows each has, with those of its history */
    private function columns(PDO $pdo): array
    {
        $found = $pdo->query(<<<'SQL'
            SELECT CONCAT(c.table_schema, '.', c.table_name), c.column_name,
                CASE t.table_type WHEN 'SYSTEM VERSIONED' THEN 'FOR SYSTEM_TIME ALL' ELSE '' END
            FROM information_schema.columns c
            JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
            WHERE c.table_name IN ('rule_orders', 'rule_plans', 'rule_logs', 'rule_history', 'rule_kept')
            SQL);
        $this->assertNotFalse($found);
        $columns = [];

        /** @var array{string, string, string} $row */
        foreach ($found->fetchAll(PDO::FETCH_NUM) as $row) {
            $rows = $pdo->query("SELECT COUNT(*) FROM {$row[0]} {$row[2]}");
            $this->assertNotFalse($rows);
            $columns["{$row[0]}.{$row[1]}"] = (int) $rows->fetchColumn();
        }

        return $columns;
    }
}
