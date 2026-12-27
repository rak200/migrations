<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;

use function array_values;
use function mb_strlen;
use function preg_replace;

/**
 * What a database is asked and set for, on connections that come with everything wrong.
 *
 * @internal
 */
#[CoversNothing] // it proves what the settings do; which ones they are is the unit suite's
#[Group('database')]
final class DatabaseTest extends DatabaseTestCase
{
    #[DataProvider('engines')]
    public function testItRunsNothingOnADatabaseThatIsNotTheOneNamed(Engine $engine): void
    {
        $name = 'none yet';

        try {
            new Database(new Connection($this->wrong($engine), 'production'), self::policy());
            $this->fail('It was taken.');
        } catch (ConnectionException $error) {
            // The line that the message has, to paste.
            $name = (string) preg_replace("~^.*\n  database: '(.+/.+)',$~s", '$1', $error->getMessage());
        }

        try {
            new Database(new Connection($this->wrong($engine), 'production', "other-{$name}"), self::policy());
            $this->fail('It was taken.');
        } catch (ConnectionException $error) {
            $this->assertSame("This is the database {$name}, and the connection is for other-{$name}. Nothing ran on it.", $error->getMessage());
        }

        $this->assertSame($name, new Database(new Connection($this->wrong($engine), 'production', $name), self::policy())->name);
    }

    #[DataProvider('engines')]
    public function testTwoStatementsAreRefusedAndNeitherRuns(Engine $engine): void
    {
        $pdo = $this->database($engine)->pdo;

        try {
            $pdo->prepare('CREATE TABLE migrations_two_a (id INT); CREATE TABLE migrations_two_b (id INT)')->execute();
            $this->fail('They ran.');
        } catch (PDOException $error) {
            $this->assertSame(match ($engine) {
                Engine::MariaDB => '42000',
                Engine::PostgreSQL => '42601',
            }, $error->getCode());
            $this->assertSame([], $this->column($engine, "SELECT table_name FROM information_schema.tables WHERE table_name LIKE 'migrations_two%'"));
        } finally {
            $pdo->prepare('DROP TABLE IF EXISTS migrations_two_a, migrations_two_b')->execute();
        }
    }

    #[DataProvider('engines')]
    public function testWhatIsWrittenIsKept(Engine $engine): void
    {
        $pdo = $this->database($engine)->pdo;

        try {
            $pdo->prepare('CREATE TABLE migrations_kept (note VARCHAR(20))')->execute();
            $pdo->prepare('INSERT INTO migrations_kept VALUES (?)')->execute(['kept']);

            $this->assertSame(['kept'], $this->column($engine, 'SELECT note FROM migrations_kept'));
        } finally {
            $pdo->prepare('DROP TABLE IF EXISTS migrations_kept')->execute();
        }
    }

    #[DataProvider('engines')]
    public function testTextInAStatementIsReadAsItWasWritten(Engine $engine): void
    {
        $database = $this->database($engine);
        $text = "it's \"é\" \\' \\\\ 💾";
        $quoted = $database->target->dialect->quoteValue($text);

        // The length too: text read in another character set comes back as it went, and is longer there.
        $rows = $database->pdo->query("SELECT CONCAT(CHAR_LENGTH({$quoted}), ' ', {$quoted})");

        $this->assertNotFalse($rows);
        $this->assertSame(mb_strlen($text) . " {$text}", $rows->fetchColumn());
    }

    #[DataProvider('engines')]
    public function testAFailureToConnectNamesNobody(Engine $engine): void
    {
        $dsn = $this->dsn($engine);
        $policy = self::policy()->connect('default', static fn (): Connection => new Connection(new PDO($dsn, 'somebody', 'wrong'), 'production'));

        $this->expectExceptionObject(new ConnectionException(match ($engine) {
            Engine::MariaDB => "The connection 'default' failed: SQLSTATE[HY000] [1045].",
            Engine::PostgreSQL => "The connection 'default' failed: SQLSTATE[08006] [7].",
        }));

        $policy->connection();
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    #[DataProvider('limits')]
    public function testTheServerTakesTheLimits(Engine $engine, string $limit, string $settings): void
    {
        $pdo = $this->database($engine, self::policy()->lockTimeout($limit))->pdo;

        // MariaDB warns of a value that it had to change.
        $row = $pdo->query(match ($engine) {
            Engine::MariaDB => "SELECT CONCAT_WS(' ', @@lock_wait_timeout, @@innodb_lock_wait_timeout, @@idle_transaction_timeout, @@wait_timeout, @@warning_count)",
            Engine::PostgreSQL => "SELECT CONCAT_WS(' ', current_setting('lock_timeout'), current_setting('idle_in_transaction_session_timeout'), current_setting('idle_session_timeout'))",
        });

        $this->assertNotFalse($row);
        $this->assertSame($settings, $row->fetchColumn());
    }

    /** @return iterable<string, array{Engine, string, string}> */
    public static function limits(): iterable
    {
        yield 'some seconds, on MariaDB' => [Engine::MariaDB, '4s', '4 4 30 600 0'];

        yield 'none, on MariaDB' => [Engine::MariaDB, 'none', '31536000 100000000 30 600 0'];

        yield 'some seconds, on PostgreSQL' => [Engine::PostgreSQL, '4s', '4s 30s 10min'];

        yield 'none, on PostgreSQL' => [Engine::PostgreSQL, 'none', '0 30s 10min'];
    }

    #[DataProvider('cuts')]
    public function testMariaDbCutsAValueOnlyWhereTheRuleIsOff(string $sql, string $refusal, string $cut): void
    {
        $strict = $this->database(Engine::MariaDB)->pdo;
        $other = $this->database(Engine::MariaDB, self::policy()->turnOff(Rule::StrictMode))->pdo;

        try {
            $strict->prepare('CREATE TABLE migrations_fits (note VARCHAR(3)) ENGINE = Aria')->execute();
            $strict->prepare("INSERT INTO migrations_fits VALUES ('abc')")->execute();

            try {
                $strict->prepare($sql)->execute();
                $this->fail('It was cut.');
            } catch (PDOException $error) {
                $this->assertStringContainsString($refusal, $error->getMessage());
            }

            $this->assertNotContains($cut, $this->column(Engine::MariaDB, 'SELECT note FROM migrations_fits'));

            $other->prepare($sql)->execute();

            $this->assertContains($cut, $this->column(Engine::MariaDB, 'SELECT note FROM migrations_fits'));
        } finally {
            $strict->prepare('DROP TABLE IF EXISTS migrations_fits')->execute();
        }
    }

    /** @return iterable<string, array{string, string, string}> a statement, how it is refused, and the value it cuts */
    public static function cuts(): iterable
    {
        yield 'a column made shorter' => ['ALTER TABLE migrations_fits MODIFY note VARCHAR(2)', '1265 Data truncated', 'ab'];

        yield 'a row after the first' => ["INSERT INTO migrations_fits VALUES ('ok'), ('longer')", '1406 Data too long', 'lon'];
    }

    public function testTheApplicationReadsAViewThatAMigrationMade(): void
    {
        $connect = function (): PDO {
            $pdo = $this->connect(Engine::MariaDB);
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');

            return $pdo;
        };
        $pdo = new Database(new Connection($connect(), 'test'), self::policy()->turnOff(Rule::RightDatabase))->pdo;

        try {
            $pdo->prepare("CREATE VIEW migrations_codes AS SELECT CONCAT('n-', 1) AS code")->execute();

            $rows = $connect()->query("SELECT code FROM migrations_codes WHERE code LIKE 'n-%'");

            $this->assertNotFalse($rows);
            $this->assertSame('n-1', $rows->fetchColumn());
        } finally {
            $pdo->prepare('DROP VIEW IF EXISTS migrations_codes')->execute();
        }
    }

    public function testPostgreSqlPutsATableInTheFirstSchemaThatIsThere(): void
    {
        $pdo = $this->database(Engine::PostgreSQL, self::policy()->searchPath('migrations nowhere', 'migrations here', 'public'))->pdo;

        try {
            $pdo->prepare('CREATE SCHEMA "migrations here"')->execute();
            $pdo->prepare('CREATE TABLE migrations_placed (id INT)')->execute();

            $this->assertSame(['migrations here'], $this->column(Engine::PostgreSQL, "SELECT table_schema FROM information_schema.tables WHERE table_name = 'migrations_placed'"));
        } finally {
            $pdo->prepare('DROP SCHEMA IF EXISTS "migrations here" CASCADE')->execute();
        }
    }

    /** A database that needs no name, on a connection with everything wrong. */
    private function database(Engine $engine, ?Policy $policy = null): Database
    {
        return new Database(new Connection($this->wrong($engine), 'test'), ($policy ?? self::policy())->turnOff(Rule::RightDatabase));
    }

    private static function policy(): Policy
    {
        return Policy::create()->targets('12.3', '18');
    }

    /** A connection that hides errors, runs two statements at once, keeps nothing, and reads text in another way. */
    private function wrong(Engine $engine): PDO
    {
        $pdo = $this->connect($engine);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);

        foreach (match ($engine) {
            Engine::MariaDB => ["SET NAMES latin1, autocommit = 0, sql_mode = 'ANSI_QUOTES,NO_BACKSLASH_ESCAPES'"],
            Engine::PostgreSQL => ["SET client_encoding = 'LATIN1'", 'SET standard_conforming_strings = off'],
        } as $setting) {
            $this->assertNotFalse($pdo->exec($setting));
        }

        return $pdo;
    }

    /** @return list<mixed> the first column of a query, on a connection of its own */
    private function column(Engine $engine, string $sql): array
    {
        $rows = $this->connect($engine)->query($sql);

        $this->assertNotFalse($rows);

        return array_values($rows->fetchAll(PDO::FETCH_COLUMN));
    }
}
