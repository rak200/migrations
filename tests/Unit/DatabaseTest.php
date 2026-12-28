<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\Migrations\LockTimeout;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Str;

use function array_slice;

/**
 * What it asks and sets. That the servers then do what it is for is for the database group to prove.
 *
 * @internal
 */
#[CoversClass(Database::class)]
final class DatabaseTest extends TestCase
{
    /** What PDO is set to on every connection. */
    private const array ATTRIBUTES = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ];

    private const string MARIADB_NAME = "SELECT CONCAT(@@hostname, '/', DATABASE())";

    private const string MARIADB_COLLATION = 'SELECT @@collation_connection';

    private const string MARIADB_SET = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, autocommit = 1, sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION', foreign_key_checks = 1, unique_checks = 1, check_constraint_checks = 1, lock_wait_timeout = 2, innodb_lock_wait_timeout = 2, idle_transaction_timeout = 30, wait_timeout = 600, max_error_count = 64";

    private const string PGSQL_NAME = "SELECT CONCAT(system_identifier, '/', current_database()) FROM pg_control_system()";

    private const string PGSQL_PATH = "SELECT current_setting('search_path')";

    private const string PGSQL_SET = "SELECT set_config('client_encoding', 'UTF8', false), set_config('standard_conforming_strings', 'on', false), set_config('search_path', ?, false), set_config('lock_timeout', ?, false), set_config('idle_in_transaction_session_timeout', ?, false), set_config('idle_session_timeout', ?, false)";

    public function testItAsksMariaDbForItsNameAndThenSetsTheConnection(): void
    {
        $pdo = self::mariaDb();
        $database = new Database(new Connection($pdo, 'production', 'db-1/app'), self::policy());

        $this->assertSame([$pdo, 'db-1/app', 'production', 2], [$database->pdo, $database->name, $database->environment, $database->lockTimeout->seconds]);
        $this->assertSame([Engine::MariaDB, '12.3.4'], [$database->target->engine, $database->target->dialect->version]);
        $this->assertSame([[self::MARIADB_NAME, []], [self::MARIADB_COLLATION, []], [self::MARIADB_SET, []], ['USE `app`', []]], $pdo->ran);
        $this->assertSame(self::ATTRIBUTES, $pdo->attributes);
    }

    public function testItAsksPostgreSqlForItsNameAndThenSetsTheConnection(): void
    {
        $pdo = self::postgreSql();
        $database = new Database(new Connection($pdo, 'production', '7412/app'), self::policy());

        $this->assertSame([$pdo, '7412/app'], [$database->pdo, $database->name]);
        $this->assertSame([Engine::PostgreSQL, '18.7'], [$database->target->engine, $database->target->dialect->version]);
        $this->assertSame([[self::PGSQL_NAME, []], [self::PGSQL_PATH, []], [self::PGSQL_SET, ['"$user", public', '2s', '30s', '600s']]], $pdo->ran);
        $this->assertSame(self::ATTRIBUTES, $pdo->attributes);
    }

    public function testPostgreSqlLooksWhereThePolicySays(): void
    {
        $pdo = self::postgreSql();

        new Database(new Connection($pdo, 'production', '7412/app'), self::policy()->searchPath('my app', 'public'));

        $this->assertSame([[self::PGSQL_NAME, []], [self::PGSQL_SET, ['"my app", "public"', '2s', '30s', '600s']]], $pdo->ran);
    }

    public function testMariaDbLooksInADatabaseWhoseNameHasToBeQuoted(): void
    {
        $pdo = new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', [self::MARIADB_NAME => 'db-1/my/app`', self::MARIADB_COLLATION => 'utf8mb4_unicode_ci']);

        new Database(new Connection($pdo, 'production', 'db-1/my/app`'), self::policy());

        $this->assertSame('USE `my/app```', $pdo->ran[3][0]);
    }

    /** A migration can change any of it, and the next one starts as the first did. */
    #[DataProvider('engines')]
    public function testItSetsTheConnectionAgainAsItWas(Engine $engine): void
    {
        $pdo = $engine === Engine::MariaDB ? self::mariaDb() : new FakePdo('pgsql', '18.7', [self::PGSQL_NAME => '7412/app', self::PGSQL_PATH => FakePdo::series('"$user", public', 'pg_catalog')]);
        $database = new Database(new Connection($pdo, 'production', ['db-1/app', '7412/app']), self::policy());
        $first = array_slice($pdo->ran, 2);
        $pdo->ran = [];

        $database->set();

        $this->assertSame($first, $pdo->ran);
    }

    /** @return iterable<string, array{Engine}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine];
        }
    }

    /** @param array{int, int, string} $limits of a table and of a row on MariaDB, and on PostgreSQL */
    #[DataProvider('limits')]
    public function testAStatementWaitsForALockAsLongAsItWasTold(string $environment, ?LockTimeout $limit, ?int $seconds, array $limits): void
    {
        $policy = self::policy()->turnOff(Rule::RightDatabase)->lockTimeout('3s')->lockTimeoutIn('quiet', '20s');
        $mariaDb = new Database(new Connection($maria = self::mariaDb(), $environment), $policy, $limit);
        $postgreSql = new Database(new Connection($pg = self::postgreSql(), $environment), $policy, $limit);

        $this->assertSame([$seconds, $seconds], [$mariaDb->lockTimeout->seconds, $postgreSql->lockTimeout->seconds]);
        $this->assertStringContainsString(", lock_wait_timeout = {$limits[0]}, innodb_lock_wait_timeout = {$limits[1]}, ", $maria->ran[2][0]);
        $this->assertSame(['"$user", public', $limits[2], '30s', '600s'], $pg->ran[2][1]);
    }

    /** @return iterable<string, array{string, ?LockTimeout, ?int, array{int, int, string}}> */
    public static function limits(): iterable
    {
        yield 'by the policy' => ['production', null, 3, [3, 3, '3s']];

        yield 'by the policy, in the environment' => ['quiet', null, 20, [20, 20, '20s']];

        yield 'by the run' => ['quiet', new LockTimeout('1s'), 1, [1, 1, '1s']];

        yield 'with no limit' => ['production', new LockTimeout('none'), null, [31536000, 100000000, '0s']];
    }

    public function testMariaDbIsNotStrictWhereTheRuleIsOff(): void
    {
        $policy = self::policy()->turnOffIn('old', Rule::StrictMode);

        new Database(new Connection($old = self::mariaDb(), 'old', 'db-1/app'), $policy);
        new Database(new Connection($other = self::mariaDb(), 'production', 'db-1/app'), $policy);

        $this->assertSame(Str::replace(self::MARIADB_SET, 'STRICT_ALL_TABLES,', ''), $old->ran[2][0]);
        $this->assertSame(self::MARIADB_SET, $other->ran[2][0]);
    }

    public function testMariaDbKeepsNoCollationOfAnotherCharacterSet(): void
    {
        $pdo = self::mariaDb('utf8mb3_unicode_ci');

        new Database(new Connection($pdo, 'production', 'db-1/app'), self::policy());

        $this->assertSame(Str::replace(self::MARIADB_SET, ' COLLATE utf8mb4_unicode_ci', ''), $pdo->ran[2][0]);
    }

    public function testMariaDbReadsASchemaAndKeepsAUuidAsThePolicySays(): void
    {
        $policy = Policy::create()->targets('12.3', schemas: SchemaNames::Database, uuids: UuidStorage::Native);

        $dialect = new Database(new Connection(self::mariaDb(), 'production', 'db-1/app'), $policy)->target->dialect;

        $this->assertInstanceOf(MariaDbDialect::class, $dialect);
        $this->assertSame([SchemaNames::Database, UuidStorage::Native, '12.3.4'], [$dialect->schemas, $dialect->uuids, $dialect->version]);
    }

    public function testTheDatabaseCanHaveMoreThanOneName(): void
    {
        $this->assertSame('db-1/app', new Database(new Connection(self::mariaDb(), 'production', ['db-1/test', 'db-1/app']), self::policy())->name);
    }

    /** @param list<string> $names */
    #[DataProvider('otherNames')]
    public function testItRefusesAnotherDatabaseBeforeItSetsAnything(array $names, string $message): void
    {
        $pdo = self::mariaDb();

        try {
            new Database(new Connection($pdo, 'production', $names), self::policy()->turnOffIn('ci', Rule::RightDatabase)->turnOff(Rule::StrictMode));
            $this->fail('It was taken.');
        } catch (ConnectionException $error) {
            $this->assertSame($message, $error->getMessage());
        }

        $this->assertSame([[self::MARIADB_NAME, []]], $pdo->ran);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function otherNames(): iterable
    {
        yield 'none' => [[], <<<'TEXT'
            The connection does not say which database it is for, so nothing ran. If this is the right one, name it in the Connection:

              database: 'db-1/app',
            TEXT];

        yield 'another' => [['db-2/app'], 'This is the database db-1/app, and the connection is for db-2/app. Nothing ran on it.'];

        yield 'two others' => [['db-2/app', 'db-2/test'], 'This is the database db-1/app, and the connection is for db-2/app or db-2/test. Nothing ran on it.'];
    }

    public function testItRefusesAConnectionThatChoseNoDatabase(): void
    {
        $this->expectExceptionObject(new ConnectionException('The connection chose no database. Its DSN takes one, as in dbname=app.'));

        // The rule is about which database it is, and here there is none.
        new Database(new Connection(new FakePdo('mysql', '12.3.4-MariaDB-ubu2404'), 'ci'), self::policy()->turnOff(Rule::RightDatabase));
    }

    public function testItRunsAStatementWithItsValues(): void
    {
        $pdo = new FakePdo('pgsql', '18.7', [self::PGSQL_NAME => '7412/app', 'SELECT ?' => 'answer']);
        $database = new Database(new Connection($pdo, 'production', '7412/app'), self::policy());

        $this->assertSame('answer', $database->run('SELECT ?', 'a', null, 7)->fetchColumn());
        $this->assertSame(['SELECT ?', ['a', null, 7]], $pdo->ran[3]);
    }

    public function testItRunsAStatementOfAMigrationWithEachValueInItsType(): void
    {
        $pdo = self::postgreSql();
        $database = new Database(new Connection($pdo, 'production', '7412/app'), self::policy());

        $database->execute(new PreparedStatement('INSERT INTO t VALUES (?, ?, ?)', ['a', false, 7]));

        $this->assertSame([['INSERT INTO t VALUES (?, ?, ?)', []]], array_slice($pdo->ran, 3));
        $this->assertSame([['a', PDO::PARAM_STR], [false, PDO::PARAM_BOOL], [7, PDO::PARAM_INT]], $pdo->bound);
    }

    public function testOnMariaDbItReadsWhatAStatementGivesToTheEnd(): void
    {
        $pdo = self::mariaDb();
        $database = new Database(new Connection($pdo, 'production', 'db-1/app'), self::policy());
        $pdo->results = [true, true, false, true];

        $database->execute(new PreparedStatement('CALL p()'));

        $this->assertSame([true], $pdo->results);

        $error = FakePdo::error('23000', 1062);
        $pdo->results = [true, $error];

        try {
            $database->execute(new PreparedStatement('CALL p()'));
            $this->fail('It failed after its first rows, and nobody saw it.');
        } catch (PDOException $caught) {
            $this->assertSame($error, $caught);
        }
    }

    public function testTheLineToPasteIsCodeThatPhpReads(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches("~\n  database: 'db-1/o\\\\'neil',$~D");

        new Database(new Connection(new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', [self::MARIADB_NAME => "db-1/o'neil"]), 'production'), self::policy());
    }

    public function testItTakesAnyDatabaseWhereTheRuleIsOff(): void
    {
        $policy = self::policy()->turnOffIn('ci', Rule::RightDatabase);

        $this->assertSame('db-1/app', new Database(new Connection(self::mariaDb(), 'ci'), $policy)->name);
        $this->assertSame('db-1/app', new Database(new Connection(self::mariaDb(), 'ci', 'db-2/app'), $policy)->name);
    }

    public function testItRefusesATransactionThatIsOpen(): void
    {
        $pdo = new FakePdo('pgsql', '18.7', [self::PGSQL_NAME => '7412/app'], true);

        try {
            new Database(new Connection($pdo, 'production', '7412/app'), self::policy());
            $this->fail('It was taken.');
        } catch (ConnectionException $error) {
            $this->assertSame('The connection has a transaction open, and a migration opens and commits its own.', $error->getMessage());
        }

        $this->assertSame([], $pdo->ran);
    }

    #[DataProvider('otherServers')]
    public function testItRefusesAServerThatMigrationsDoNotRunOn(string $driver, string $version): void
    {
        $this->expectExceptionObject(new UnsupportedTargetException('Migrations run on MariaDB from 12.3 and on PostgreSQL from 18, and this server is neither.'));

        new Database(new Connection(new FakePdo($driver, $version), 'production', 'db-1/app'), self::policy());
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherServers(): iterable
    {
        yield 'MySQL' => ['mysql', '8.4.3'];

        yield 'a MariaDB too old' => ['mysql', '11.8.9-MariaDB-ubu2404'];

        yield 'a PostgreSQL too old' => ['pgsql', '17.12'];

        yield 'SQLite' => ['sqlite', '3.45.1'];
    }

    public function testItRefusesAnEngineThatThePolicyDoesNotHave(): void
    {
        $this->expectExceptionObject(new UnsupportedTargetException('The connection is to PostgreSQL, and the policy has no version of it. targets() takes one.'));

        new Database(new Connection(self::postgreSql(), 'production', '7412/app'), Policy::create()->targets(mariadb: '12.3'));
    }

    private static function mariaDb(string $collation = 'utf8mb4_unicode_ci'): FakePdo
    {
        return new FakePdo('mysql', '12.3.4-MariaDB-ubu2404', [self::MARIADB_NAME => 'db-1/app', self::MARIADB_COLLATION => $collation]);
    }

    private static function postgreSql(): FakePdo
    {
        return new FakePdo('pgsql', '18.7', [self::PGSQL_NAME => '7412/app', self::PGSQL_PATH => '"$user", public']);
    }

    private static function policy(): Policy
    {
        return Policy::create()->targets('12.3', '18');
    }
}
