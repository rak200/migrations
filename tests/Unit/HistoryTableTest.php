<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\HistoryTable;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;

use function array_map;
use function array_slice;

/**
 * What it asks and runs. That the servers then do what it is for is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(HistoryTable::class)]
final class HistoryTableTest extends TestCase
{
    private const string OURS = 'rak200/migrations, format 1';

    private const string MARIADB_COMMENT = 'SELECT table_comment FROM information_schema.tables WHERE table_schema = ? AND table_name = ?';

    private const string PGSQL_COMMENT = "SELECT COALESCE(obj_description(c.oid, 'pg_class'), '') FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?";

    private const string PGSQL_TABLES = "SELECT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'p', 'f') AND n.nspname <> 'information_schema' AND n.nspname NOT LIKE 'pg\\_%' AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')";

    /** @param list<string> $asked the schema and the table it looks for */
    #[DataProvider('places')]
    public function testItIsWhereThePolicySays(Engine $engine, Policy $policy, string $database, string $name, array $asked): void
    {
        [$table, $pdo] = self::table($engine, $policy, [], $database);

        $this->assertSame($name, $table->name);
        $this->assertFalse($table->exists());
        $this->assertSame([self::comment($engine), $asked], self::ran($pdo)[0]);
    }

    /** @return iterable<string, array{Engine, Policy, string, string, list<string>}> */
    public static function places(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, Policy::create(), 'db-1/app', '`app`.`migrations_history`', ['app', 'migrations_history']];

        yield 'MariaDB, with another name' => [Engine::MariaDB, Policy::create()->history('blog'), 'db-1/app', '`app`.`blog_history`', ['app', 'blog_history']];

        yield 'MariaDB, in a database of its own' => [Engine::MariaDB, Policy::create()->history(ownDatabase: true), 'db-1/app', '`app_migrations`.`migrations_history`', ['app_migrations', 'migrations_history']];

        yield 'MariaDB, with both' => [Engine::MariaDB, Policy::create()->history('blog', true), 'db-1/app', '`app_migrations`.`blog_history`', ['app_migrations', 'blog_history']];

        yield 'MariaDB, with a name that has to be quoted' => [Engine::MariaDB, Policy::create(), 'db-1/my.app/2`', '`my.app/2```.`migrations_history`', ['my.app/2`', 'migrations_history']];

        yield 'PostgreSQL' => [Engine::PostgreSQL, Policy::create(), '7412/app', '"migrations"."history"', ['migrations', 'history']];

        yield 'PostgreSQL, with another name, and no database of its own' => [Engine::PostgreSQL, Policy::create()->history('blog', true), '7412/app', '"blog"."history"', ['blog', 'history']];
    }

    #[DataProvider('engines')]
    public function testItIsThereWhenItsCommentSaysSo(Engine $engine): void
    {
        $this->assertTrue(self::table($engine, Policy::create(), [self::comment($engine) => self::OURS])[0]->exists());
    }

    #[DataProvider('strangers')]
    public function testItRefusesATableItDoesNotRead(string $comment, string $message): void
    {
        [$table, $pdo] = self::table(Engine::MariaDB, Policy::create(), [self::MARIADB_COMMENT => $comment]);

        foreach ([$table->exists(...), $table->create(...)] as $use) {
            try {
                $use();
                $this->fail('It was taken.');
            } catch (HistoryException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }

        $this->assertSame([[self::MARIADB_COMMENT, ['app', 'migrations_history']], [self::MARIADB_COMMENT, ['app', 'migrations_history']]], self::ran($pdo));
    }

    /** @return iterable<string, array{string, string}> */
    public static function strangers(): iterable
    {
        yield 'of a newer release' => ['rak200/migrations, format 2', 'A newer release of rak200/migrations made the history `app`.`migrations_history`, and this one does not read it. Update it in this project.'];

        yield 'of something else' => ['Migrations', 'The table `app`.`migrations_history` is there, and is not a history of rak200/migrations. history(), in the policy, takes another name for it.'];

        yield 'with no comment' => ['', 'The table `app`.`migrations_history` is there, and is not a history of rak200/migrations. history(), in the policy, takes another name for it.'];
    }

    public function testMariaDbIsAskedWhetherItHidesTheTable(): void
    {
        $refusal = static function (int $number): PDOException {
            $error = new PDOException('It cannot be read.');
            $error->errorInfo = ['42000', $number, 'It cannot be read.'];

            return $error;
        };

        $read = 'SELECT 1 FROM `app`.`migrations_history` LIMIT 0';
        [$none, $pdo] = self::table(Engine::MariaDB, Policy::create(), [$read => $refusal(1146)]);
        [$hidden] = self::table(Engine::MariaDB, Policy::create(), [$read => $denied = $refusal(1142)]);
        [$other, $postgreSql] = self::table(Engine::PostgreSQL, Policy::create());

        $this->assertFalse($none->exists());
        $this->assertSame([$read, []], self::ran($pdo)[1]);
        $this->assertFalse($other->exists());
        $this->assertCount(1, self::ran($postgreSql), 'PostgreSQL hides none.');

        $this->expectExceptionObject($denied);
        $hidden->exists();
    }

    #[DataProvider('engines')]
    public function testItIsNotMadeTwice(Engine $engine): void
    {
        [$table, $pdo] = self::table($engine, Policy::create()->history(ownDatabase: true), [self::comment($engine) => self::OURS]);

        $table->create();

        $this->assertCount(1, self::ran($pdo));
    }

    public function testItIsMadeOnMariaDb(): void
    {
        [$table, $pdo] = self::table(Engine::MariaDB, Policy::create());

        $table->create();
        $made = self::ran($pdo)[2][0];

        $this->assertCount(3, self::ran($pdo));
        $this->assertStringStartsWith("CREATE TABLE `app`.`migrations_history` (\n", $made);
        $this->assertStringEndsWith(") ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT = 'rak200/migrations, format 1'", $made);
    }

    public function testItIsMadeInADatabaseOfItsOwn(): void
    {
        [$table, $pdo] = self::table(Engine::MariaDB, Policy::create()->history(ownDatabase: true), [], 'db-1/my-app');

        $table->create();
        $ran = self::ran($pdo);

        $this->assertCount(4, $ran);
        $this->assertSame('CREATE DATABASE IF NOT EXISTS `my-app_migrations` CHARACTER SET utf8mb4', $ran[2][0]);
        $this->assertStringStartsWith("CREATE TABLE `my-app_migrations`.`migrations_history` (\n", $ran[3][0]);
    }

    public function testItIsMadeOnPostgreSql(): void
    {
        [$table, $pdo] = self::table(Engine::PostgreSQL, Policy::create()->history('blog', true));

        $table->create();
        $made = self::ran($pdo)[1][0];

        $this->assertCount(2, self::ran($pdo));
        $this->assertStringContainsString("WHERE nspname = 'blog') THEN\n        CREATE SCHEMA \"blog\";\n", $made);
        $this->assertStringContainsString("CREATE TABLE \"blog\".\"history\" (\n", $made);
        $this->assertStringContainsString("COMMENT ON TABLE \"blog\".\"history\" IS 'rak200/migrations, format 1';", $made);
    }

    /** @param string $refused how the statement starts that the server refuses */
    #[DataProvider('makings')]
    public function testWhenTheServerRefusesToMakeItItSaysWhy(Engine $engine, string $refused): void
    {
        $denied = FakePdo::error('42000', 1142, "Denied.\x1B[2K");
        [$table] = self::table($engine, Policy::create()->history(ownDatabase: true), [$refused => $denied]);

        try {
            $table->create();
            $this->fail('It was made.');
        } catch (HistoryException $error) {
            $this->assertSame("The history {$table->name} cannot be made, and without it nothing runs. The server says: Denied.\\u{1B}[2K", $error->getMessage());
            $this->assertSame($denied, $error->getPrevious());
        }
    }

    /** @return iterable<string, array{Engine, string}> */
    public static function makings(): iterable
    {
        yield 'its database' => [Engine::MariaDB, 'CREATE DATABASE'];

        yield 'the table' => [Engine::MariaDB, 'CREATE TABLE'];

        yield 'the table, on PostgreSQL' => [Engine::PostgreSQL, 'DO $$'];
    }

    /** @param list<string> $values */
    #[DataProvider('neighbours')]
    public function testItIsAloneWhenThereIsNoOtherTable(Engine $engine, SchemaNames $schemas, string $sql, array $values): void
    {
        [$alone, $pdo] = self::table($engine, Policy::create()->history(ownDatabase: true), [$sql => false], "db-1/it's", $schemas);
        [$other] = self::table($engine, Policy::create()->history(ownDatabase: true), [$sql => 1], "db-1/it's", $schemas);

        $this->assertTrue($alone->isAlone());
        $this->assertSame([[$sql, $values]], self::ran($pdo));
        $this->assertFalse($other->isAlone());
    }

    /** @return iterable<string, array{Engine, SchemaNames, string, list<string>}> */
    public static function neighbours(): iterable
    {
        $tables = "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_type IN ('BASE TABLE', 'SYSTEM VERSIONED') AND NOT (table_schema = ? AND table_name = ?) AND table_schema";

        yield 'MariaDB' => [Engine::MariaDB, SchemaNames::Prefix, "{$tables} = 'it''s')", ["it's_migrations", 'migrations_history']];

        yield 'MariaDB, where a schema is a database' => [Engine::MariaDB, SchemaNames::Database, "{$tables} NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys'))", ["it's_migrations", 'migrations_history']];

        yield 'PostgreSQL' => [Engine::PostgreSQL, SchemaNames::Prefix, self::PGSQL_TABLES . ' AND NOT (n.nspname = ? AND c.relname = ?))', ['migrations', 'history']];
    }

    /** @param list<string> $values */
    #[DataProvider('older')]
    public function testTablesAreOlderWhenNoHistoryTellsOfThem(Engine $engine, SchemaNames $schemas, string $sql, array $values): void
    {
        [$late, $pdo] = self::table($engine, Policy::create()->history('blog'), [$sql => 1], 'db-1/my/app', $schemas);
        [$none] = self::table($engine, Policy::create()->history('blog'), [$sql => 0], 'db-1/my/app', $schemas);

        $this->assertTrue($late->hasOlderTables());
        $this->assertSame([[$sql, $values]], self::ran($pdo));
        $this->assertFalse($none->hasOlderTables());
    }

    /** @return iterable<string, array{Engine, SchemaNames, string, list<string>}> */
    public static function older(): iterable
    {
        $sql = "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_type IN ('BASE TABLE', 'SYSTEM VERSIONED') AND table_schema = ? AND NOT (table_schema = ? AND table_name = ?)) AND NOT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema IN (?, ?) AND table_comment LIKE ? AND NOT (table_schema = ? AND table_name = ?))";
        $values = ['my/app', 'my/app', 'blog_history', 'my/app', 'my/app_migrations', 'rak200/migrations, format %', 'my/app', 'blog_history'];

        yield 'MariaDB' => [Engine::MariaDB, SchemaNames::Prefix, $sql, $values];

        yield 'MariaDB, where a schema is a database' => [Engine::MariaDB, SchemaNames::Database, $sql, $values];

        yield 'PostgreSQL' => [Engine::PostgreSQL, SchemaNames::Prefix, self::PGSQL_TABLES . " AND NOT (n.nspname = ? AND c.relname = ?)) AND NOT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'r' AND obj_description(c.oid, 'pg_class') LIKE ? AND NOT (n.nspname = ? AND c.relname = ?))", ['blog', 'history', 'rak200/migrations, format %', 'blog', 'history']];
    }

    #[DataProvider('engines')]
    public function testItSaysWhetherThereAreTablesWhereANewOneWouldGo(Engine $engine): void
    {
        $sql = match ($engine) {
            Engine::MariaDB => "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_type IN ('BASE TABLE', 'SYSTEM VERSIONED') AND table_schema = DATABASE() AND table_comment NOT LIKE ?)",
            Engine::PostgreSQL => self::PGSQL_TABLES . " AND n.nspname = current_schema() AND COALESCE(obj_description(c.oid, 'pg_class'), '') NOT LIKE ?)",
        };
        [$some, $pdo] = self::table($engine, Policy::create()->history(ownDatabase: true), [$sql => 1]);
        [$none] = self::table($engine, Policy::create(), [$sql => 0]);

        $this->assertTrue($some->hasTables());
        $this->assertSame([[$sql, ['rak200/migrations, format %']]], self::ran($pdo));
        $this->assertFalse($none->hasTables());
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    /** @param list<string> $values */
    #[DataProvider('others')]
    public function testItFindsTheOtherHistoriesOfTheDatabase(Engine $engine, string $sql, array $values, string $name): void
    {
        [$table, $pdo] = self::table($engine, Policy::create()->history('blog'), [$sql => [['place' => 'my', 'name' => 'old`"history']]]);

        $others = $table->others();

        $this->assertSame([[$sql, $values]], self::ran($pdo));
        $this->assertSame([$name], array_map(static fn (HistoryTable $other): string => $other->name, $others));
        // It is read where it is.
        $this->assertFalse($others[0]->exists());
        $this->assertSame([self::comment($engine), ['my', 'old`"history']], self::ran($pdo)[1]);
    }

    /** @return iterable<string, array{Engine, string, list<string>, string}> */
    public static function others(): iterable
    {
        yield 'MariaDB' => [
            Engine::MariaDB,
            'SELECT table_schema AS place, table_name AS name FROM information_schema.tables WHERE table_comment = ? AND NOT (table_schema = ? AND table_name = ?) AND table_schema IN (?, ?)',
            [self::OURS, 'app', 'blog_history', 'app', 'app_migrations'],
            '`my`.`old``"history`',
        ];

        yield 'PostgreSQL' => [
            Engine::PostgreSQL,
            "SELECT n.nspname AS place, c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE obj_description(c.oid, 'pg_class') = ? AND NOT (n.nspname = ? AND c.relname = ?) AND c.relkind = 'r' AND has_schema_privilege(n.oid, 'USAGE') AND has_table_privilege(c.oid, 'SELECT')",
            [self::OURS, 'blog', 'history'],
            '"my"."old`""history"',
        ];
    }

    private static function comment(Engine $engine): string
    {
        return match ($engine) {
            Engine::MariaDB => self::MARIADB_COMMENT,
            Engine::PostgreSQL => self::PGSQL_COMMENT,
        };
    }

    /**
     * @param array<string, Answer> $answers
     *
     * @return array{HistoryTable, FakePdo}
     */
    private static function table(Engine $engine, Policy $policy, array $answers = [], string $database = 'db-1/app', SchemaNames $schemas = SchemaNames::Prefix): array
    {
        $policy->targets('12.3', '18', $schemas)->turnOff(Rule::RightDatabase);
        [$driver, $version] = match ($engine) {
            Engine::MariaDB => ['mysql', '12.3.4-MariaDB-ubu2404'],
            Engine::PostgreSQL => ['pgsql', '18.7'],
        };
        $pdo = new FakePdo($driver, $version, ['SELECT CONCAT(' => $database] + $answers);

        return [new HistoryTable(new Database(new Connection($pdo, 'test'), $policy), $policy), $pdo];
    }

    /** @return list<array{string, list<null|int|string>}> what ran since the connection was set */
    private static function ran(FakePdo $pdo): array
    {
        return array_slice($pdo->ran, $pdo->getAttribute(FakePdo::ATTR_DRIVER_NAME) === 'mysql' ? 4 : 3);
    }
}
