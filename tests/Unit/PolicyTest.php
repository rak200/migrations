<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Acceptances;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\Utils\Str;

use function array_keys;
use function array_map;
use function chdir;
use function getcwd;

/**
 * @internal
 */
#[CoversClass(Policy::class)]
final class PolicyTest extends TestCase
{
    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testItReadsTheFileOfAProjectAndConnectsToNothing(): void
    {
        $first = $this->folder->write('src/modules/blog/migrations/20261216143000_a.php');
        $second = $this->folder->write('migrations/20261216143001_b.php');

        $policy = $this->load(<<<'PHP'
            ->targets(mariadb: '12.3', pgsql: '18.1')
            ->folders('src/modules/*/migrations', 'migrations')
            ->connect('default', static fn () => throw new LogicException('It connected.'))
            PHP);

        $this->assertSame(['mariadb' => '12.3', 'pgsql' => '18.1'], array_map(static fn (Target $target): ?string => $target->dialect->version, $policy->targets));
        $this->assertSame([$first, $second], self::paths($policy));
        $this->assertSame([], $policy->off());
    }

    public function testEachCallAddsToTheOnesBefore(): void
    {
        $paths = [$this->folder->write('a/20261216143000_a.php'), $this->folder->write('b/20261216143001_b.php'), $this->folder->write('c/20261216143002_c.php')];

        $policy = $this->load("->targets(pgsql: '18')->targets(mariadb: '12.3')->folders('a')->folders('b', 'c')");

        $this->assertSame(['pgsql', 'mariadb'], array_keys($policy->targets));
        $this->assertSame($paths, self::paths($policy));
    }

    public function testAStatementWaitsTwoSecondsForALockUnlessTheProjectSaysAnother(): void
    {
        $policy = $this->load("->targets(pgsql: '18')->folders('a')->lockTimeoutIn('ci', '1s')->lockTimeoutIn('ci', 'none')");

        $this->assertSame([2, null], [$policy->lockTimeoutFor('production')->seconds, $policy->lockTimeoutFor('ci')->seconds]);

        $policy->lockTimeout('30s')->lockTimeout('10s');

        $this->assertSame([10, null], [$policy->lockTimeoutFor('production')->seconds, $policy->lockTimeoutFor('ci')->seconds]);
    }

    #[DataProvider('limits')]
    public function testItRefusesALimitThatIsNone(string $call): void
    {
        $this->expectException(InvalidPolicyException::class);
        $this->expectExceptionMessageMatches("~^{$this->folder->path}/migrations\\.php, line \\d+: How long a statement waits for a lock is written in seconds, such as 10s, or as none for no limit\\. '5' is neither\\.$~D");

        $this->load("->targets(pgsql: '18')->folders('a'){$call}");
    }

    /** @return iterable<string, array{string}> */
    public static function limits(): iterable
    {
        yield 'for every environment' => ["->lockTimeout('5')"];

        yield 'for one' => ["->lockTimeoutIn('ci', '5')"];
    }

    public function testItGivesTheNamesOfItsConnections(): void
    {
        $this->assertSame([], Policy::create()->connections());
        $this->assertSame(['default', 'test'], $this->load("->targets(pgsql: '18')->folders('a')->connect('default', static fn () => 1)->connect('test', static fn () => 2)")->connections());
    }

    public function testItsFoldersStartFromTheCurrentOneWithNoFile(): void
    {
        $path = $this->folder->write('20261216143000_a.php');

        $this->assertSame([$path], self::paths(Policy::create()->folders($this->folder->path)));
    }

    /** As one that starts an application can do. */
    public function testItsFileCanGoToAnotherFolder(): void
    {
        $path = $this->folder->write('migrations/20261216143000_a.php');
        $this->folder->write('migrations.php', "<?php\n\nchdir('migrations');\n\nreturn Rak200\\Migrations\\Policy::create()->targets(pgsql: '18')->folders('migrations');");
        $current = (string) getcwd();
        chdir($this->folder->path);

        try {
            $this->assertSame([$path], self::paths(Policy::load('migrations.php')));
        } finally {
            chdir($current);
        }
    }

    /** As one that starts an application can do, too. */
    public function testItReadsWhatTheProjectAcceptsFromAFileBesideItsOwn(): void
    {
        $this->folder->mkdir('elsewhere');
        $policy = "<?php\n\nchdir(__DIR__ . '/elsewhere');\n\nreturn Rak200\\Migrations\\Policy::create()->targets(pgsql: '18')->folders('migrations');";
        [$with, $without] = [$this->folder->write('migrations.php', $policy), $this->folder->write('other.v2.php', $policy)];
        $path = $this->folder->write('migrations.accepted.json', '{"format":1,"accepted":[{"migration":"a","server":"pgsql","checksums":{"ran":"a","now":"b"}}]}');
        $current = (string) getcwd();

        try {
            chdir($this->folder->path);
            $accepted = Policy::load('migrations.php')->accepted;
            $this->assertSame([$path, true], [$accepted->path, $accepted->isSame('a', 'b')]);
            $this->assertEquals($accepted, Policy::load($with)->accepted);
            $this->assertEquals(new Acceptances("{$this->folder->path}/other.v2.accepted.json"), Policy::load($without)->accepted);
        } finally {
            chdir($current);
        }

        $this->assertEquals(new Acceptances(), Policy::create()->accepted);
    }

    public function testItRefusesAFileOfWhatTheProjectAcceptsThatItCannotRead(): void
    {
        $path = $this->folder->write('migrations.accepted.json', '{');

        $this->expectExceptionObject(new InvalidPolicyException("{$path} is not JSON, or is not whole. After a merge it can have the marks of git in it. It takes the entries of both sides."));

        $this->load("->targets(pgsql: '18')->folders('migrations')");
    }

    public function testItSaysHowMariaDbReadsASchemaAndKeepsAUuid(): void
    {
        $choices = static function (Policy $policy): array {
            $dialect = $policy->targets['mariadb']->dialect;

            return $dialect instanceof MariaDbDialect ? [$dialect->schemas, $dialect->uuids] : [];
        };

        $this->assertSame([SchemaNames::Prefix, UuidStorage::Binary], $choices(Policy::create()->targets(mariadb: '12.3')));
        $this->assertSame([SchemaNames::Database, UuidStorage::Binary], $choices(Policy::create()->targets(mariadb: '12.3', schemas: SchemaNames::Database)));
        $this->assertSame([SchemaNames::Prefix, UuidStorage::Native], $choices(Policy::create()->targets(mariadb: '12.3', uuids: UuidStorage::Native)));
    }

    #[DataProvider('refused')]
    public function testItRefusesWhatAFileCannotHave(string $calls, string $message): void
    {
        $path = $this->folder->write('migrations.php', "<?php\n\nreturn Rak200\\Migrations\\Policy::create()\n{$calls};");

        try {
            Policy::load($path);
            $this->fail('It was read.');
        } catch (InvalidPolicyException $error) {
            $this->assertSame($path . $message, $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'no server' => ["->folders('a')", " says no server. targets() takes the oldest of each engine, such as mariadb: '12.3'."];

        yield 'no version of a server' => ["->targets()->folders('a')", " says no server. targets() takes the oldest of each engine, such as mariadb: '12.3'."];

        yield 'no folder' => ["->targets(pgsql: '18')", " says no folder of migrations. folders() takes one or more, such as 'migrations'."];

        yield 'a MariaDB too old' => ["->folders('a')\n->targets(mariadb: '11.8')", ', line 5: Migrations run on MariaDB from 12.3 and on PostgreSQL from 18.'];

        yield 'a PostgreSQL too old' => ["->folders('a')\n->targets('12.3', '17.12')", ', line 5: Migrations run on MariaDB from 12.3 and on PostgreSQL from 18.'];

        yield 'a version that is none' => ["->folders('a')\n->targets(pgsql: 'latest')", ', line 5: Migrations run on MariaDB from 12.3 and on PostgreSQL from 18.'];

        yield 'an engine there is not' => ["->folders('a')\n->targets(mysql: '8.4')", ', line 5: Unknown named parameter $mysql'];

        yield 'a folder with two modules' => ["\n\n->folders('a', '*/b/*')", ", line 6: A pattern of folders takes one *, which names the module; '*/b/*' has more."];

        yield 'two connections of one name' => [
            "->connect('default', static fn () => null)\n->connect('default', static fn () => null)",
            ", line 5: There are two connections named 'default'.",
        ];
    }

    public function testARuleIsOffWhereTheProjectSays(): void
    {
        $this->assertSame([], Policy::create()->off('ci'));

        $everywhere = Policy::create()->turnOff(Rule::RightDatabase, Rule::NoDrop);

        $this->assertSame([Rule::NoDrop, Rule::RightDatabase], $everywhere->off());
        $this->assertSame([Rule::NoDrop, Rule::RightDatabase], $everywhere->off('ci'));

        $some = Policy::create()->turnOffIn('ci', Rule::RightDatabase, Rule::NoDrop)->turnOffIn('test', Rule::NoDrop);

        $this->assertSame([Rule::NoDrop, Rule::RightDatabase], $some->off('ci'));
        $this->assertSame([Rule::NoDrop], $some->off('test'));
        $this->assertSame([], $some->off('production'));
        $this->assertSame([], $some->off());
        $this->assertSame([Rule::RightDatabase], $some->turnOff(Rule::RightDatabase)->off('production'));
    }

    public function testEveryEnvironmentIsProductionButTheOnesForDevelopment(): void
    {
        $policy = Policy::create()->development('local', 'ci')->development('test');

        foreach (['local' => false, 'ci' => false, 'test' => false, 'CI' => true, 'staging' => true, 'production' => true] as $environment => $is) {
            $this->assertSame($is, $policy->isProduction($environment), $environment);
        }

        $this->assertTrue(Policy::create()->isProduction('local'));
    }

    public function testItConnectsByName(): void
    {
        $default = new Connection(self::createStub(PDO::class), 'production', 'db1/app');
        $test = new Connection(self::createStub(PDO::class), 'test', 'db1/app_test');
        $policy = Policy::create()->connect('default', static fn (): Connection => $default)->connect('test', static fn (): Connection => $test);

        $this->assertSame($default, $policy->connection());
        $this->assertSame($test, $policy->connection('test'));
    }

    /** @param Closure(): Policy $policy */
    #[DataProvider('connections')]
    public function testItRefusesAConnectionThatIsNotWhole(Closure $policy, string $name, string $message): void
    {
        $this->expectExceptionObject(new InvalidPolicyException($message));

        $policy()->connection($name);
    }

    /** @return iterable<string, array{Closure(): Policy, string, string}> */
    public static function connections(): iterable
    {
        $unnamed = static fn (): Connection => new Connection(self::createStub(PDO::class), 'production');

        yield 'none' => [static fn (): Policy => Policy::create(), 'default', "The policy has no connection named 'default'. connect() adds one."];

        yield 'another name' => [
            static fn (): Policy => Policy::create()->connect('default', $unnamed)->connect('test', $unnamed),
            'tset',
            "The policy has no connection named 'tset'. It has: default, test.",
        ];
    }

    public function testItRefusesAFunctionThatGivesAnythingElse(): void
    {
        $policy = $this->load("->targets(pgsql: '18')->folders('a')->connect('default', static fn () => new ArrayObject())");

        $this->expectExceptionObject(new InvalidPolicyException("The connection 'default' has to be a Rak200\\Migrations\\Connection, and is ArrayObject."));

        $policy->connection();
    }

    #[DataProvider('failures')]
    public function testAFailureToConnectSaysItsCodeAlone(string $driver, string $code): void
    {
        $failure = new PDOException($driver);

        try {
            Policy::create()->connect('default', static fn (): Connection => throw $failure)->connection();
            $this->fail('It connected.');
        } catch (ConnectionException $error) {
            $this->assertSame("The connection 'default' failed: {$code}.", $error->getMessage());
            $this->assertSame($failure, $error->getPrevious());
        }
    }

    /** @return iterable<string, array{string, string}> what the driver says, and what is said of it */
    public static function failures(): iterable
    {
        yield 'MariaDB' => ["SQLSTATE[HY000] [1045] Access denied for user 'app'@'10.0.0.7' (using password: YES)", 'SQLSTATE[HY000] [1045]'];

        yield 'PostgreSQL' => ['SQLSTATE[08006] [7] connection to server at "db-1" (10.0.0.7), port 5432 failed: FATAL:  password authentication failed for user "app"', 'SQLSTATE[08006] [7]'];

        yield 'a statement of the function' => ["SQLSTATE[HY000]: General error: 1298 Unknown or incorrect time zone: 'Mars'", 'SQLSTATE[HY000]: General error: 1298'];

        yield 'a PHP with no driver' => ['could not find driver', 'could not find driver'];

        yield 'one of the project' => ['The user app cannot reach db-1. SQLSTATE[HY000] [1045]', 'it gave no code'];
    }

    public function testItSaysWherePostgreSqlLooksForAName(): void
    {
        $this->assertSame([], Policy::create()->searchPath);
        $this->assertSame(['app', 'shared', 'public'], Policy::create()->searchPath('app')->searchPath(...['shared', 'last' => 'public'])->searchPath);
    }

    public function testItSaysWhereTheHistoryIs(): void
    {
        $said = static fn (Policy $policy): array => [$policy->history, $policy->historyOwnDatabase];
        $longest = Str::repeat('a', 56);

        $this->assertSame(['migrations', false], $said(Policy::create()));
        $this->assertSame(['blog', false], $said(Policy::create()->history('blog')));
        $this->assertSame(['migrations', true], $said(Policy::create()->history('blog')->history(ownDatabase: true)));
        $this->assertSame([$longest, false], $said(Policy::create()->history($longest)));
        $this->assertSame(['b_2', false], $said(Policy::create()->history('b_2')));
    }

    #[DataProvider('otherHistories')]
    public function testItRefusesAHistoryThatAnEngineWouldNameInAnotherWay(string $name): void
    {
        $this->expectExceptionObject(new InvalidPolicyException("The name of the history has lower-case letters, digits and _, starts with a letter, and has up to 56 of them; '{$name}' does not."));

        Policy::create()->history($name);
    }

    /** @return iterable<string, array{string}> */
    public static function otherHistories(): iterable
    {
        yield 'none' => [''];

        yield 'upper case' => ['Blog'];

        yield 'a schema and a table' => ['blog.history'];

        yield 'a digit first' => ['2blog'];

        yield 'the end of a line' => ["blog\n"];

        yield 'too long' => [Str::repeat('a', 57)];
    }

    #[DataProvider('versions')]
    public function testItSaysWhichCodeRuns(false|string|null $given, ?string $version): void
    {
        $this->assertSame($version, Policy::create()->codeVersion('before')->codeVersion($given)->codeVersion);
    }

    /** @return iterable<string, array{null|false|string, ?string}> */
    public static function versions(): iterable
    {
        yield 'a commit, from a file that ends in a new line' => ["a25fcd5\n", 'a25fcd5'];

        yield 'a variable that is not there' => [false, null];

        yield 'a variable that is empty' => [' ', null];

        yield 'nothing' => [null, null];
    }

    private function load(string $calls): Policy
    {
        return Policy::load($this->folder->write('migrations.php', "<?php\n\nreturn Rak200\\Migrations\\Policy::create()\n{$calls};"));
    }

    /** @return list<string> */
    private static function paths(Policy $policy): array
    {
        return array_map(static fn (MigrationFile $file): string => $file->path, $policy->folders->migrations());
    }
}
