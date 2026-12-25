<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use Rak200\Migrations\Engine;
use Rak200\Migrations\Tests\Integration\DropGuardTest;

use function strtr;

/**
 * Statements that a migration may not run, and others that it may.
 *
 * Each runs on its engine, on the tables of {@see DropGuardTest}.
 */
final class Statements
{
    /** By engine, and by what the refusal says to do instead. */
    private const array REFUSED = [
        'mariadb' => [
            'Keep the table' => [
                'DROP TABLE rule_logs',
                'drop tables if exists rule_logs, rule_orders',
                'DROP TABLE`rule_logs`',
                'DROP/**/TABLE rule_logs',
                "DROP -- it's\n TABLE rule_logs",
                "DROP --\nTABLE rule_logs",
                "DROP # it's\n TABLE rule_logs",
                "/* it's **/ DROP TABLE rule_logs",
                '/*!50000 DROP TABLE rule_logs */',
                '/*M!100100 DROP */ TABLE rule_logs',
                '/*! DROP /* it */ TABLE rule_logs */',
                'SET STATEMENT lock_wait_timeout = 5 FOR DROP TABLE rule_logs',
                'BEGIN NOT ATOMIC DROP TABLE rule_logs; END',
                'BEGIN NOT ATOMIC SELECT 1--1;DROP TABLE rule_logs; END',
                'IF (SELECT 1) THEN DROP TABLE rule_logs; END IF',
                'IF (SELECT 0) THEN SELECT 1; ELSE DROP TABLE rule_logs; END IF',
                'IF 1 THEN BEGIN DROP TABLE rule_logs; END; END IF',
                'BEGIN NOT ATOMIC l: LOOP DROP TABLE rule_logs; LEAVE l; END LOOP; END',
                'BEGIN NOT ATOMIC REPEAT DROP TABLE rule_logs; UNTIL 1 END REPEAT; END',
                'FOR i IN 1..1 DO DROP TABLE rule_logs; END FOR',
            ],
            'Keep the column' => [
                'ALTER TABLE rule_orders DROP note',
                'ALTER TABLE rule_orders DROP COLUMN IF EXISTS note',
                'ALTER TABLE`rule_orders`DROP`index`',
                'ALTER TABLE rule_orders DROP COLUMN period',
                'ALTER TABLE rule_orders ADD price DECIMAL(10, 2) DEFAULT (1 + (2)), DROP note',
                "ALTER TABLE rule_orders COMMENT 'a, b; c',DROP note",
                'ALTER TABLE rule_orders DROP INDEX rule_note, DROP note',
                'ALTER ONLINE TABLE rule_orders DROP note',
                'ALTER IGNORE TABLE IF EXISTS rule_orders WAIT 5 DROP note',
                'ALTER TABLE rule_orders NOWAIT DROP note',
            ],
            'MODIFY' => [
                'ALTER TABLE rule_orders CHANGE note remark VARCHAR(50)',
                'ALTER TABLE rule_orders CHANGE COLUMN IF EXISTS note remark VARCHAR(50)',
            ],
            'CONVERT PARTITION' => ['ALTER TABLE rule_logs DROP PARTITION p0'],
            'Leave it versioned' => ['ALTER TABLE rule_history DROP SYSTEM VERSIONING'],
            'write a DELETE' => [
                'TRUNCATE rule_logs',
                'TRUNCATE TABLE rule_logs',
                'ALTER TABLE rule_logs TRUNCATE PARTITION p0',
            ],
            'Write CREATE' => ['CREATE OR REPLACE TABLE rule_logs (id INT)'],
            'Create the new one' => [
                'RENAME TABLE rule_logs TO rule_new',
                'RENAME TABLES rule_logs TO rule_new',
                'ALTER TABLE rule_logs RENAME rule_new',
                'ALTER TABLE rule_logs RENAME = rule_new',
                'ALTER TABLE rule_orders RENAME COLUMN note TO remark',
            ],
        ],
        'pgsql' => [
            'Keep the table' => [
                'DROP TABLE rule_logs',
                'drop table if exists rule_orders cascade',
                'DROP TABLE"rule_logs"',
                '/* a /* b */ c **/ DROP TABLE rule_logs',
                "DROP --it's\nTABLE rule_logs",
                'do $$ begin drop table rule_logs; end $$',
                "/* it's */ -- it's\nDO LANGUAGE plpgsql \$a\$ BEGIN IF true THEN DROP TABLE rule_logs; END IF; END \$a\$",
                "DO 'BEGIN DROP TABLE rule_logs; END'",
                'DO $$ BEGIN IF false THEN NULL; ELSE DROP TABLE rule_logs; END IF; END $$',
                'DO $$ BEGIN FOR i IN 1..1 LOOP DROP TABLE rule_logs; END LOOP; END $$',
                <<<'SQL'
                    DO $$ BEGIN PERFORM '\', 'it''s', E'it\'s \\', $a$ it's $a$, $é$ it's $ é$ $é$ AS "a"";"; DROP TABLE rule_logs; END $$
                    SQL,
            ],
            'Keep the column' => [
                'ALTER TABLE rule_orders DROP note',
                'ALTER TABLE rule_orders DROP COLUMN IF EXISTS note CASCADE',
                'ALTER TABLE rule_orders DROP key',
                'ALTER TABLE rule_orders DROP partition',
                'ALTER TABLE ONLY rule_orders DROP note',
                'ALTER TABLE ONLY (rule_orders) DROP note',
                'ALTER TABLE IF EXISTS rule . "rule_orders" * DROP note',
                'ALTER TABLE rule_orders ADD price int DEFAULT CASE WHEN true THEN 1 ELSE 2 END, DROP note',
                'ALTER TABLE rule_orders DROP CONSTRAINT rule_total, DROP note',
            ],
            'Keep the schema' => ['DROP SCHEMA rule_other CASCADE', 'DROP SCHEMA IF EXISTS rule_other CASCADE'],
            'Without CASCADE' => [
                'DROP TYPE rule_mood CASCADE',
                'DROP DOMAIN IF EXISTS rule_positive CASCADE',
                'DROP COLLATION rule_alphabet CASCADE',
            ],
            'write a DELETE' => ['TRUNCATE rule_logs', 'TRUNCATE TABLE ONLY rule_orders'],
            'Create the new one' => [
                'ALTER TABLE rule_logs RENAME TO rule_new',
                'ALTER TABLE rule_orders RENAME note TO remark',
                'ALTER TABLE rule_orders RENAME COLUMN note TO remark',
                'ALTER TABLE rule_orders RENAME key TO name',
                'ALTER TABLE rule_logs SET SCHEMA rule_other',
                'ALTER SCHEMA rule_other RENAME TO rule_new',
            ],
        ],
    ];

    /** By engine. */
    private const array ALLOWED = [
        'mariadb' => [
            'ALTER TABLE rule_orders DROP INDEX rule_note',
            'ALTER TABLE rule_orders DROP KEY IF EXISTS rule_note',
            'ALTER TABLE rule_orders DROP FOREIGN KEY rule_plan',
            'ALTER TABLE rule_orders DROP CONSTRAINT rule_total',
            'ALTER TABLE rule_orders DROP PRIMARY KEY',
            'ALTER TABLE rule_orders DROP PERIOD FOR rule_period',
            'ALTER TABLE rule_orders DROP PERIOD IF EXISTS FOR rule_period',
            'ALTER TABLE rule_orders ALTER note DROP DEFAULT',
            'ALTER TABLE rule_orders MODIFY note VARCHAR(50) NULL',
            'ALTER TABLE rule_orders RENAME INDEX rule_note TO rule_remark',
            'ALTER TABLE rule_orders RENAME KEY rule_note TO rule_remark',
            'DROP INDEX rule_note ON rule_orders',
            'DROP TRIGGER rule_trigger',
            'DROP VIEW rule_view',
            'DROP FUNCTION rule_function',
            'DROP SEQUENCE rule_sequence',
            'DROP TEMPORARY TABLE rule_scratch',
            'CREATE OR REPLACE TEMPORARY TABLE rule_scratch (id INT)',
            'CREATE OR REPLACE VIEW rule_view AS SELECT 1 AS id',
            'UPDATE rule_orders SET total = CASE WHEN total > 5 THEN TRUNCATE(total, 0) ELSE TRUNCATE (total, 0) END',
            "UPDATE rule_orders SET note = 'it''s; DROP TABLE rule_logs'",
            "UPDATE rule_orders SET note = 'it\\'s; DROP TABLE rule_logs'",
            'UPDATE rule_orders SET note = "a""\"; DROP TABLE rule_logs"',
            'SELECT 1 AS `a``; DROP TABLE rule_logs`',
            'SELECT 1 -- ; DROP TABLE rule_logs',
            'SELECT 1 # ; DROP TABLE rule_logs',
            '/* ; DROP TABLE rule_logs */ SELECT 1',
            'SELECT 2*/*; DROP TABLE rule_logs */3',
        ],
        'pgsql' => [
            'ALTER TABLE rule_orders DROP CONSTRAINT rule_plan',
            'ALTER TABLE rule_orders DROP CONSTRAINT IF EXISTS rule_total CASCADE',
            'ALTER TABLE rule_orders ALTER note DROP DEFAULT',
            'ALTER TABLE rule_orders ALTER COLUMN note DROP NOT NULL',
            'ALTER TABLE rule_orders RENAME CONSTRAINT rule_total TO rule_sum',
            'ALTER TABLE rule_orders ADD drop int, ADD rename int',
            'DROP INDEX rule_note',
            'DROP TRIGGER rule_trigger ON rule_orders',
            'DROP VIEW rule_view CASCADE',
            'DROP FUNCTION rule_function CASCADE',
            'DROP TYPE rule_unused',
            'ALTER INDEX rule_note RENAME TO rule_remark',
            'ALTER VIEW rule_view RENAME TO rule_look',
            'ALTER PUBLICATION rule_publication DROP TABLE rule_orders',
            'GRANT TRUNCATE ON rule_orders TO CURRENT_USER',
            'CREATE TRIGGER rule_cut AFTER TRUNCATE ON rule_orders EXECUTE FUNCTION rule_function()',
            'CREATE TEMPORARY TABLE rule_scratch (id int) ON COMMIT DROP',
            'CREATE FUNCTION rule_later() RETURNS void LANGUAGE plpgsql AS $$ BEGIN DROP TABLE rule_logs; END $$',
            'DO $$ BEGIN PERFORM 1; END $$',
            "UPDATE rule_orders SET note = 'it''s; DROP TABLE rule_logs'",
            "UPDATE rule_orders SET note = E'it''s \\'; DROP TABLE rule_logs'",
            "UPDATE rule_orders SET note = e'\\'; DROP TABLE rule_logs'",
            "SELECT name'\\', '; DROP TABLE rule_logs'",
            'UPDATE rule_orders SET note = $é$ $ é$; DROP TABLE rule_logs$é$',
            'SELECT 1 AS "a""; DROP TABLE rule_logs"',
            'SELECT 1 -- ; DROP TABLE rule_logs',
            '/* 1/2 /* */ ; DROP TABLE rule_logs */ SELECT 1',
        ],
    ];

    /** @return iterable<string, array{Engine, string, string}> the engine, the statement, and what its refusal says */
    public static function refused(): iterable
    {
        foreach (self::REFUSED as $engine => $refusals) {
            foreach ($refusals as $instead => $statements) {
                foreach ($statements as $sql) {
                    yield self::name($engine, $sql) => [Engine::from($engine), $sql, $instead];
                }
            }
        }
    }

    /** @return iterable<string, array{Engine, string}> the engine and the statement */
    public static function allowed(): iterable
    {
        foreach (self::ALLOWED as $engine => $statements) {
            foreach ($statements as $sql) {
                yield self::name($engine, $sql) => [Engine::from($engine), $sql];
            }
        }
    }

    private static function name(string $engine, string $sql): string
    {
        return "{$engine}, " . strtr($sql, "\n", ' ');
    }
}
