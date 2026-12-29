<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Direction;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\History;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Plan;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Reversal;
use Rak200\Migrations\Rule;
use Rak200\Migrations\State;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function abs;
use function array_map;
use function array_merge;
use function array_values;
use function getenv;
use function json_encode;
use function preg_replace;
use function str_repeat;
use function time;

/**
 * That each server keeps what ran, and gives it back as it was.
 *
 * @internal
 */
#[CoversNothing] // it proves what the servers do with the statements; which ones they are is the unit suite's
#[Group('database')]
final class HistoryTest extends DatabaseTestCase
{
    /** The databases that a test makes besides the one it has. */
    private const array DATABASES = ['migrations_shop', 'migrations_shop_migrations', 'migrations_blog', 'migrations_blog_migrations'];

    /** A user that a test makes, with fewer rights. */
    private const string USER = 'migrations_test';

    /** The engine of the test, once it made a database there. */
    private ?Engine $engine = null;

    protected function tearDown(): void
    {
        if ($this->engine === null) {
            return;
        }

        $administrator = $this->administrator($this->engine);

        foreach (self::DATABASES as $database) {
            // FORCE ends the connections that the test still has.
            $administrator->exec("DROP DATABASE IF EXISTS {$database}" . ($this->engine === Engine::PostgreSQL ? ' WITH (FORCE)' : ''));
        }

        $administrator->exec('DROP USER IF EXISTS ' . self::USER);
    }

    #[DataProvider('engines')]
    public function testReadingMakesNothing(Engine $engine): void
    {
        [$history] = $this->history($engine);

        $this->assertSame([], $history->attempts());
        $this->assertSame([], $this->tables($engine));

        $history->create();
        $history->create();

        $this->assertSame([], $history->attempts());
        $this->assertSame([match ($engine) {
            Engine::MariaDB => 'migrations_shop.migrations_history',
            Engine::PostgreSQL => 'migrations.history',
        }], $this->tables($engine));
    }

    #[DataProvider('engines')]
    public function testWhatRanComesBackAsItWas(Engine $engine): void
    {
        [$history, $database] = $this->history($engine);
        // Longer than the 64 KB of a TEXT on MariaDB, with text of every kind and a value of every type.
        $long = str_repeat("é'\\\"\n💾 \x00 ? ", 20_000);
        $statement = new PreparedStatement('INSERT INTO t VALUES (?, ?, ?, ?, ?)', [$long, 1.1, null, true, "\xFF"], offsets: [22, 25, 28, 31, 34]);
        $applied = self::recorded($database, [$statement]);
        $recorded = new RecordedMigration($applied->target, $applied->checksum, $applied->fileChecksum, $applied->sql, RecordedSql::encodeReversal(new Reversal([[$statement]], true)));

        $history->create();
        $id = $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, $recorded, ['NoDrop']);
        $running = $history->attempts()[0];

        $this->assertSame([$id, null, '20261226120000', 'add_plans', Direction::Up, State::Running, 1, 1, 0, null, null], self::of($running));
        $this->assertEquals($recorded, $running->recorded);
        $this->assertSame([$long, 1.1, null, true, "\xFF"], $running->recorded->statements()[0]->parameters);
        $this->assertSame([$long, 1.1, null, true, "\xFF"], $running->recorded->reversal()?->statements()[0]->parameters);
        $this->assertLessThan(60, abs(time() - $running->startedAt->getTimestamp()), 'It is in UTC.');

        $history->advance($id, 1);
        $history->finish($id, 1, 1234);
        $done = $history->attempts()[0];

        $this->assertSame([$id, null, '20261226120000', 'add_plans', Direction::Up, State::Done, 1, 1, 1, null, true], self::of($done));
        $this->assertEquals($running->startedAt, $done->startedAt);
        $this->assertGreaterThan($done->startedAt, $done->finishedAt);
    }

    #[DataProvider('engines')]
    public function testOfAnErrorOnlyTheCodeIsKept(Engine $engine): void
    {
        [$history, $database] = $this->history($engine);
        $history->create();
        $id = $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database));

        $database->run('CREATE TABLE people (email VARCHAR(50) PRIMARY KEY)');
        $database->run("INSERT INTO people VALUES ('someone@example.com')");

        try {
            $database->run("INSERT INTO people VALUES ('someone@example.com')");
            $this->fail('It was taken.');
        } catch (PDOException $error) {
            $this->assertStringContainsString('someone@example.com', $error->getMessage());
            $history->finish($id, 0, 5, $error);
        }

        $this->assertSame([State::Failed, $engine === Engine::MariaDB ? '1062' : '23505'], [$history->attempts()[0]->state, $history->attempts()[0]->errorCode]);
        $this->assertStringNotContainsString('someone@example.com', (string) json_encode($this->rows($engine)));
    }

    #[DataProvider('engines')]
    public function testARowGoesWithTheTransactionItIsIn(Engine $engine): void
    {
        // The history has to say its engine, or it would take one with no transactions.
        [$history, $database] = $this->history($engine, $engine === Engine::MariaDB ? ['SET default_storage_engine = Aria'] : []);
        $history->create();

        $database->pdo->beginTransaction();
        $id = $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database));
        $history->finish($id, 1, 5);
        $attempt = $history->attempts()[0];
        $this->assertGreaterThan($attempt->startedAt, $attempt->finishedAt, 'The clock goes on inside it.');
        $database->pdo->rollBack();

        $this->assertSame([], $history->attempts());

        $this->expectException(HistoryException::class);
        $history->finish($id, 1, 5);
    }

    #[DataProvider('engines')]
    public function testAnAttemptThatEndedIsNotChanged(Engine $engine): void
    {
        [$history, $database] = $this->history($engine);
        $history->create();
        $id = $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database));
        $history->finish($id, 1, 5);
        $before = $this->rows($engine);

        foreach ([static fn () => $history->advance($id, 2), static fn () => $history->finish($id, 2, 6)] as $change) {
            try {
                $change();
                $this->fail('It was changed.');
            } catch (HistoryException) {
                $this->assertSame($before, $this->rows($engine));
            }
        }
    }

    #[DataProvider('engines')]
    public function testTheLastAttemptOfAMigrationIsItsState(Engine $engine): void
    {
        [$history, $database] = $this->history($engine);
        $history->create();
        $run = static function (string $path, ?string $module, Direction $direction, int $batch) use ($history, $database): void {
            $history->finish($history->start(new MigrationFile($path, $module), $direction, $batch, self::recorded($database)), 1, 5);
        };

        // Three modules whose names a collation could take for one, and a project's own folder.
        $run('20261226120000_a.php', 'blog', Direction::Up, 1);
        $run('20261226120000_a.php', 'Blog', Direction::Up, 1);
        $run('20261226120000_a.php', 'blóg', Direction::Up, 1);
        $run('20261226120000_a.php', null, Direction::Up, 1);
        $run('20261226120001_b.php', 'blog', Direction::Up, 2);
        $run('20261226120001_b.php', 'blog', Direction::Down, 3);
        $run('20261226120000_a.php', null, Direction::Down, 4);
        $run('20261226120000_a.php', null, Direction::Up, 5);

        $this->assertSame([
            [2, 'Blog', Direction::Up],
            [1, 'blog', Direction::Up],
            [3, 'blóg', Direction::Up],
            [6, 'blog', Direction::Down],
            [8, null, Direction::Up],
        ], array_map(static fn (Attempt $attempt): array => [$attempt->id, $attempt->module, $attempt->direction], $history->attempts()));
    }

    /** @param list<string> $places where each of the four histories is */
    #[DataProvider('places')]
    public function testTwoDatabasesOnOneServerNeverShareAHistory(Engine $engine, bool $ownDatabase, array $places): void
    {
        $this->make($engine, 'migrations_shop');
        $this->make($engine, 'migrations_blog');
        $found = [];

        // In each database, one project with the name that every history has, and one with another.
        foreach (['migrations_shop', 'migrations_blog'] as $number => $database) {
            foreach (['migrations', 'other'] as $name) {
                [$history, $connection] = $this->history($engine, policy: Policy::create()->history($name, $ownDatabase), database: $database, make: false);

                $this->assertSame([], $history->attempts());
                $history->create();
                $history->start(new MigrationFile("2026122612000{$number}_{$name}.php"), Direction::Up, 1, self::recorded($connection));
                $found[] = $history->attempts()[0]->name . $history->attempts()[0]->version;
                $this->assertCount(1, $history->attempts());
            }
        }

        $this->assertSame(['migrations20261226120000', 'other20261226120000', 'migrations20261226120001', 'other20261226120001'], $found);
        $this->assertSame($places, array_merge($this->tables($engine), $engine === Engine::PostgreSQL ? $this->tables($engine, 'migrations_blog') : []));
    }

    /** @return iterable<string, array{Engine, bool, list<string>}> */
    public static function places(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, false, ['migrations_blog.migrations_history', 'migrations_blog.other_history', 'migrations_shop.migrations_history', 'migrations_shop.other_history']];

        yield 'MariaDB, in a database of its own' => [Engine::MariaDB, true, ['migrations_blog_migrations.migrations_history', 'migrations_blog_migrations.other_history', 'migrations_shop_migrations.migrations_history', 'migrations_shop_migrations.other_history']];

        yield 'PostgreSQL' => [Engine::PostgreSQL, true, ['migrations.history', 'other.history', 'migrations.history', 'other.history']];
    }

    #[DataProvider('engines')]
    public function testATableItDoesNotReadIsRefusedAndStaysAsItIs(Engine $engine): void
    {
        [$history, $database] = $this->history($engine);
        $history->create();
        $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database));
        $before = $this->rows($engine);

        foreach (['rak200/migrations, format 2' => 'A newer release of rak200/migrations made', 'the history of the shop' => 'is not a history of rak200/migrations'] as $comment => $reason) {
            $database->run(match ($engine) {
                Engine::MariaDB => "ALTER TABLE migrations_history COMMENT = '{$comment}'",
                Engine::PostgreSQL => "COMMENT ON TABLE migrations.history IS '{$comment}'",
            });

            foreach ([$history->attempts(...), $history->create(...)] as $use) {
                try {
                    $use();
                    $this->fail('It was taken.');
                } catch (HistoryException $error) {
                    $this->assertStringContainsString($reason, $error->getMessage());
                }
            }
        }

        $this->assertSame($before, $this->rows($engine));
    }

    /** @param string ...$others what else is there, and is no table of the application */
    #[DataProvider('left')]
    public function testAHistoryOverADatabaseWithNoTableIsRefused(Engine $engine, bool $ownDatabase, string $create, string ...$others): void
    {
        [$history, $database] = $this->history($engine, policy: Policy::create()->history(ownDatabase: $ownDatabase));
        $history->create();
        $history->finish($history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database, [new PreparedStatement($create, [])])), 1, 5);
        $database->run($create);

        foreach (['CREATE VIEW cheap AS SELECT 1 AS id', ...$others] as $other) {
            $database->run($other);
        }

        $this->assertCount(1, $history->attempts());

        $database->run('DROP TABLE plans');

        try {
            $history->attempts();
            $this->fail('It was taken.');
        } catch (HistoryException $error) {
            // The way out that the message has, followed to the letter.
            $database->run((string) preg_replace('~^.*:\n\n  (DROP TABLE .+);$~s', '$1', $error->getMessage()));
        }

        $this->assertSame([], $history->attempts());
    }

    /** @return iterable<string, array{0: Engine, 1: bool, 2: string, 3?: string, 4?: string}> */
    public static function left(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, false, 'CREATE TABLE plans (id INT)'];

        yield 'MariaDB, with a table that keeps its old rows' => [Engine::MariaDB, false, 'CREATE TABLE plans (id INT) WITH SYSTEM VERSIONING'];

        yield 'MariaDB, in a database of its own' => [Engine::MariaDB, true, 'CREATE TABLE plans (id INT)'];

        yield 'PostgreSQL' => [Engine::PostgreSQL, false, 'CREATE TABLE plans (id INT)'];

        yield 'PostgreSQL, with a table in parts' => [Engine::PostgreSQL, false, 'CREATE TABLE plans (id INT) PARTITION BY HASH (id)'];

        yield 'PostgreSQL, with a table of an extension' => [Engine::PostgreSQL, false, 'CREATE TABLE plans (id INT)', 'CREATE TABLE spatial_ref_sys (srid INT)', 'ALTER EXTENSION plpgsql ADD TABLE spatial_ref_sys'];
    }

    public function testATableInAnotherDatabaseCountsWhereASchemaIsOne(): void
    {
        $this->make(Engine::MariaDB, 'migrations_blog');
        [$history, $database] = $this->history(Engine::MariaDB, policy: Policy::create()->targets('12.3', schemas: SchemaNames::Database));
        $history->create();
        $history->finish($history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database, [new PreparedStatement('CREATE TABLE plans (id INT)', [])])), 1, 5);
        $database->run('CREATE TABLE migrations_blog.plans (id INT)');

        $this->assertCount(1, $history->attempts());
    }

    #[DataProvider('storages')]
    public function testMariaDbKeepsAUuidAsThePolicySays(UuidStorage $uuids, UuidStorage $other, string $type): void
    {
        $policy = static fn (UuidStorage $uuids): Policy => Policy::create()->targets('12.3', uuids: $uuids);
        $uuid = '0190a5c8-7d3e-7b1a-9c4f-2e6d8b0a1f35';
        $folder = new TemporaryFolder();

        try {
            $file = $folder->migration(<<<PHP
                yield Table::create('plans')->column(Rak200\\SqlBuilder\\Ddl\\Column::create('id', Rak200\\SqlBuilder\\Ddl\\Enum\\DataType::Uuid)->primaryKey());
                yield Rak200\\SqlBuilder\\Dml\\Insert::create()->into('plans')->columns('id')->values(Rak200\\SqlBuilder\\Common\\Expr::uuid('{$uuid}'));
                PHP);
            [$history, $database] = $this->history(Engine::MariaDB, policy: $policy($uuids));
            $recorded = RecordedMigration::fromPlan(new Plan($database->target, [$file])->migrations[0]);
            $history->create();
            $id = $history->start($file, Direction::Up, 1, $recorded);

            foreach ($recorded->statements() as $statement) {
                $database->execute($statement);
            }

            $history->finish($id, 2, 5);

            $this->assertSame([$type], self::all($database->pdo, "SELECT column_type FROM information_schema.columns WHERE table_schema = 'migrations_shop' AND table_name = 'plans'", PDO::FETCH_COLUMN));
            $this->assertSame($uuid, $database->run(Select::create()->select(Expr::uuidColumn('id'))->from('plans')->prepare($database->target->dialect)->sql)->fetchColumn());
            $this->assertNull($history->attempts()[0]->recorded->compare($file));

            // A database made from now on would have the other type, and this one stays as it is.
            [$later] = $this->history(Engine::MariaDB, policy: $policy($other), make: false);

            $this->assertFalse($later->attempts()[0]->recorded->compare($file)?->edited);
        } finally {
            $folder->remove();
        }
    }

    /** @return iterable<string, array{UuidStorage, UuidStorage, string}> */
    public static function storages(): iterable
    {
        yield 'as its bytes' => [UuidStorage::Binary, UuidStorage::Native, 'binary(16)'];

        yield 'in its own type' => [UuidStorage::Native, UuidStorage::Binary, 'uuid'];
    }

    public function testPostgreSqlTakesASchemaThatAnAdministratorMade(): void
    {
        $administrator = $this->make(Engine::PostgreSQL, 'migrations_shop');
        $this->addUser(Engine::PostgreSQL);
        [$history, $database] = $this->history(Engine::PostgreSQL, make: false, user: self::USER);

        try {
            $history->create();
            $this->fail('It made a schema with no right to.');
        } catch (HistoryException $error) {
            $this->assertStringStartsWith('The history "migrations"."history" cannot be made, and without it nothing runs. The server says: SQLSTATE[42501]', $error->getMessage());
        }

        $administrator->exec('CREATE SCHEMA migrations AUTHORIZATION ' . self::USER);
        $history->create();
        $history->start(new MigrationFile('20261226120000_add_plans.php'), Direction::Up, 1, self::recorded($database));

        $this->assertSame([self::USER], self::all($administrator, 'SELECT db_user FROM migrations.history', PDO::FETCH_COLUMN));
    }

    #[DataProvider('engines')]
    public function testAUserWhoCannotReadItIsToldSo(Engine $engine): void
    {
        $this->make($engine, 'migrations_shop');
        $this->addUser($engine, 'migrations_shop');
        $policy = Policy::create()->history(ownDatabase: true);
        [$history] = $this->history($engine, policy: $policy, make: false);
        $history->create();
        [$other] = $this->history($engine, policy: $policy, make: false, user: self::USER);

        // To read it as a history where nothing was applied would be worse than an error.
        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('~1142 SELECT command denied|permission denied for schema migrations~');

        $other->attempts();
    }

    /** @return list<mixed> what tells an attempt from another, and whether it has an end */
    private static function of(Attempt $attempt): array
    {
        return [$attempt->id, $attempt->module, $attempt->version->value, $attempt->name, $attempt->direction, $attempt->state, $attempt->batch, $attempt->total, $attempt->done, $attempt->errorCode, $attempt->finishedAt === null ? null : true];
    }

    /** @param list<PreparedStatement> $statements */
    private static function recorded(Database $database, array $statements = []): RecordedMigration
    {
        return new RecordedMigration($database->target, 'the checksum', 'the checksum of the file', RecordedSql::encode([$statements]));
    }

    /**
     * The history of a database made for the test, on a connection that gives rows and times in its own way.
     *
     * @param list<string> $settings what to run on the connection
     * @param bool         $make     whether to make the database, or it is there
     *
     * @return array{History, Database}
     */
    private function history(Engine $engine, array $settings = [], ?Policy $policy = null, string $database = 'migrations_shop', bool $make = true, ?string $user = null): array
    {
        if ($make) {
            $this->make($engine, $database);
        }

        $pdo = $user === null ? $this->administrator($engine, $database) : $this->connect($engine, $database, $user);
        $pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_UPPER);
        $pdo->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        foreach (array_merge($settings, match ($engine) {
            Engine::MariaDB => ["SET time_zone = '+09:00'"],
            Engine::PostgreSQL => ["SET timezone = 'Asia/Tokyo'", "SET datestyle = 'German'"],
        }) as $setting) {
            $pdo->exec($setting);
        }

        $policy ??= Policy::create();
        $policy = ($policy->targets === [] ? $policy->targets('12.3', '18') : $policy)->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($pdo, 'test'), $policy);

        return [new History($database, $policy), $database];
    }

    /** Makes a database, and gives a connection to it. */
    private function make(Engine $engine, string $database): PDO
    {
        $administrator = $this->administrator($engine);
        $this->engine = $engine;
        $administrator->exec("CREATE DATABASE {$database}");

        return $this->administrator($engine, $database);
    }

    /** Makes the user, who connects with the password of the tests, and on MariaDB can read one database. */
    private function addUser(Engine $engine, ?string $database = null): void
    {
        $administrator = $this->administrator($engine);
        $password = $administrator->quote((string) getenv('TEST_DATABASE_PASSWORD'));

        $administrator->exec(match ($engine) {
            Engine::MariaDB => 'CREATE USER ' . self::USER . " IDENTIFIED BY {$password}",
            Engine::PostgreSQL => 'CREATE USER ' . self::USER . " PASSWORD {$password}",
        });

        if ($engine === Engine::MariaDB) {
            $administrator->exec("GRANT SELECT ON {$database}.* TO " . self::USER);
        }
    }

    /** @return list<mixed> the rows of the history, as another program reads them */
    private function rows(Engine $engine): array
    {
        return self::all($this->administrator($engine, 'migrations_shop'), 'SELECT * FROM ' . match ($engine) {
            Engine::MariaDB => 'migrations_history',
            Engine::PostgreSQL => 'migrations.history',
        } . ' ORDER BY id');
    }

    /** @return list<mixed> the tables in the databases of a test, with their schemas */
    private function tables(Engine $engine, string $database = 'migrations_shop'): array
    {
        return self::all($this->administrator($engine, $database), "SELECT CONCAT(table_schema, '.', table_name) FROM information_schema.tables WHERE table_type = 'BASE TABLE' AND " . match ($engine) {
            Engine::MariaDB => "table_schema LIKE 'migrations%'",
            Engine::PostgreSQL => "table_schema NOT IN ('pg_catalog', 'information_schema')",
        } . ' ORDER BY 1', PDO::FETCH_COLUMN);
    }

    /** @return list<mixed> */
    private static function all(PDO $pdo, string $sql, int $mode = PDO::FETCH_ASSOC): array
    {
        $rows = $pdo->query($sql);

        self::assertNotFalse($rows);

        return array_values($rows->fetchAll($mode));
    }
}
