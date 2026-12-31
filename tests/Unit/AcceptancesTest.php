<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Acceptances;
use Rak200\Migrations\Difference;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;
use function explode;
use function file_get_contents;
use function hash;
use function json_decode;
use function putenv;
use function str_replace;
use function substr_count;

/**
 * @internal
 */
#[CoversClass(Acceptances::class)]
final class AcceptancesTest extends TestCase
{
    /** It gives other SQL when something outside its file changes. */
    private const string BODY = "yield new RawSql('SELECT 1', 'SELECT 1'); \$sql = 'SELECT \"' . getenv('MIGRATIONS_TEST') . '\"'; yield new RawSql(\$sql, \$sql);";

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        putenv('MIGRATIONS_TEST=a/ç');
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
        putenv('MIGRATIONS_TEST');
    }

    public function testWithNoFileNothingIsAccepted(): void
    {
        $path = "{$this->folder->path}/migrations.accepted.json";
        $difference = $this->difference('20260101000000_a');

        foreach ([new Acceptances($path), Acceptances::load($path)] as $accepted) {
            $this->assertSame([$path, false, false, true], [$accepted->path, $accepted->has($difference), $accepted->isSame('a', 'b'), $accepted->isSame('a', 'a')]);
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame('migrations.accepted.json', new Acceptances()->path);
    }

    public function testWhatIsAcceptedGoesToTheFileWithBothSqls(): void
    {
        $difference = $this->difference('20260101000000_a', 'blog');
        $before = new Acceptances($path = "{$this->folder->path}/x.accepted.json");

        $accepted = $before->with($difference);

        $this->assertSame([false, true], [$before->has($difference), $accepted->has($difference)]);
        $this->assertFileDoesNotExist($path);

        $accepted->write();

        $ran = hash('sha256', "[\"SELECT 1\"]\n[\"SELECT \\\"a/ç\\\"\"]");
        $now = hash('sha256', "[\"SELECT 1\"]\n[\"SELECT \\\"b\\\"\"]");
        $this->assertStringEqualsFile($path, <<<JSON
            {
                "format": 1,
                "accepted": [
                    {
                        "migration": "blog/20260101000000_a",
                        "server": "mariadb",
                        "ran": [
                            "SELECT \\"a/ç\\""
                        ],
                        "now": [
                            "SELECT \\"b\\""
                        ],
                        "checksums": {
                            "ran": "{$ran}",
                            "now": "{$now}"
                        }
                    }
                ]
            }

            JSON);
        $this->assertEquals($accepted, Acceptances::load($path));
    }

    /** The file is tracked, and a migration can take a value from somewhere that is not. */
    public function testTheFileHasNoValueAndNothingThatATerminalObeys(): void
    {
        $body = "yield Insert::create()->into(\"plans\\x1B\")->columns('name')->values(getenv('MIGRATIONS_TEST'));";
        $path = "{$this->folder->path}/x.accepted.json";
        $difference = $this->difference('20260101000000_a', body: $body);
        $this->assertStringContainsString("VALUES ('a/ç')", (string) $difference);

        new Acceptances($path)->with($difference)->write();

        $said = (string) file_get_contents($path);
        $this->assertSame(2, substr_count($said, '"INSERT INTO `plans\\\u{1B}` (`name`) VALUES (?)"'), $said);
        $this->assertStringNotContainsString('ç', $said);
    }

    /** So that two branches that accept the same write the same, whatever the order. */
    public function testTheyAreInTheOrderOfTheirMigrationsAndServers(): void
    {
        $of = [
            $this->difference('20260101000000_a'),
            $this->difference('20260101000000_a', server: new PostgresDialect('18')),
            $this->difference('20260102000000_b'),
            $this->difference('20260101000000_a', 'blog'),
        ];
        $written = function (Difference ...$differences): string {
            $accepted = new Acceptances($path = "{$this->folder->path}/x.accepted.json");

            foreach ($differences as $difference) {
                $accepted = $accepted->with($difference);
            }

            $accepted->write();

            return (string) file_get_contents($path);
        };

        $text = $written($of[3], $of[2], $of[1], $of[0]);

        $this->assertSame($text, $written(...$of));

        /** @var array{accepted: list<array{migration: string, server: string}>} $read */
        $read = json_decode($text, true);
        $this->assertSame(
            ['20260101000000_a on mariadb', '20260101000000_a on pgsql', '20260102000000_b on mariadb', 'blog/20260101000000_a on mariadb'],
            array_map(static fn (array $entry): string => "{$entry['migration']} on {$entry['server']}", $read['accepted'])
        );
    }

    /**
     * As after two releases, where a database can have the SQL of any of the three.
     *
     * @param list<array{string, string}> $pairs
     */
    #[DataProvider('chains')]
    public function testWhatDoesTheSameAsOneOfThemDoesTheSameAsTheOthers(array $pairs): void
    {
        $accepted = self::accepting([...$pairs, ['x', 'y']]);

        foreach (['a', 'b', 'c', 'd'] as $one) {
            foreach (['a', 'b', 'c', 'd'] as $other) {
                $this->assertTrue($accepted->isSame($one, $other), "{$one} and {$other}");
            }

            $this->assertFalse($accepted->isSame($one, 'x'), $one);
            $this->assertFalse($accepted->isSame('y', $one), $one);
        }

        $this->assertTrue($accepted->isSame('y', 'x'));
    }

    /** @return iterable<string, array{list<array{string, string}>}> */
    public static function chains(): iterable
    {
        yield 'one after another' => [[['a', 'b'], ['b', 'c'], ['c', 'd']]];

        yield 'the last ones first' => [[['c', 'd'], ['b', 'c'], ['a', 'b']]];

        yield 'two pairs, and then what is between them' => [[['a', 'b'], ['c', 'd'], ['d', 'b']]];

        yield 'back to the first, as after a release that takes it back' => [[['a', 'b'], ['b', 'a'], ['b', 'c'], ['a', 'c'], ['a', 'd'], ['a', 'd']]];

        yield 'all from the first' => [[['a', 'b'], ['a', 'c'], ['a', 'd']]];

        yield 'all to the last' => [[['a', 'd'], ['b', 'd'], ['c', 'd']]];
    }

    /** What it gives now can be what ran in another database, after the code of before came back. */
    public function testItIsAcceptedBothWaysAndInEveryOtherDatabase(): void
    {
        $difference = $this->difference('20260101000000_a');
        $accepted = new Acceptances()->with($difference);
        $this->assertNotNull($difference->rendered);

        $this->assertTrue($accepted->has(new Difference($difference->file, true, $difference->rendered, $difference->recorded)));
        $this->assertFalse($accepted->has(new Difference($difference->file, false, $difference->recorded, null, new InvalidMigrationException('why'))));
    }

    public function testItRefusesOneThatWasEdited(): void
    {
        $difference = $this->difference('20260101000000_a');
        $edited = new Difference($difference->file, true, $difference->recorded, $difference->rendered);

        $this->expectExceptionObject(new RefusedException("Only what changed outside the file can be accepted, and this did not:\n\n{$edited}"));

        new Acceptances()->with($difference, $edited);
    }

    /**
     * What was accepted would never come again. The last two are of what changed while a person looked at it.
     *
     * @param string $then what the file reads when a person sees the difference
     * @param string $now  the same, once they accept it
     */
    #[TestWith(['random', 'random'])]
    #[TestWith(['b', 'a/ç'])]
    #[TestWith(['b', 'none'])]
    public function testItRefusesOneThatDoesNotGiveTheSameSqlTwice(string $then, string $now): void
    {
        $file = $this->folder->migration("\$read = getenv('MIGRATIONS_TEST'); yield \$read === 'none' ? 1 : new RawSql('SELECT \"' . (\$read === 'random' ? uniqid(more_entropy: true) : \$read) . '\"');");
        $recorded = RecordedMigration::fromPlan(new PlannedMigration($file, self::target()));
        putenv("MIGRATIONS_TEST={$then}");
        $difference = $recorded->compare($file);
        $this->assertTrue($difference?->isAcceptable());
        putenv("MIGRATIONS_TEST={$now}");

        $this->expectExceptionObject(new RefusedException("{$file->path} did not give the same SQL twice, so nothing was accepted. Where it has a random value, write in its place the one that ran."));

        new Acceptances()->with($difference);
    }

    #[DataProvider('unreadable')]
    public function testItRefusesAFileThatItCannotRead(string $text, string $message): void
    {
        $path = $this->folder->write('migrations.accepted.json', $text);

        $this->expectExceptionObject(new InvalidPolicyException("{$path} {$message}"));

        Acceptances::load($path);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadable(): iterable
    {
        $json = 'is not JSON, or is not whole. After a merge it can have the marks of git in it. It takes the entries of both sides.';
        $form = 'is in a form that this release of rak200/migrations does not read. A newer one may.';
        $entry = '{"migration":"a","server":"pgsql","ran":[],"now":[],"checksums":{"ran":"a","now":"b"}}';

        yield 'the marks of a merge' => ["{\n<<<<<<< HEAD\n}", $json];

        yield 'nothing in it' => ['', $json];

        yield 'no object' => ['1', $form];

        yield 'no form' => ["{\"accepted\":[{$entry}]}", $form];

        yield 'a later form' => ["{\"format\":2,\"accepted\":[{$entry}]}", $form];

        yield 'nothing accepted' => ['{"format":1}', $form];

        yield 'no list' => ["{\"format\":1,\"accepted\":{\"a\":{$entry}}}", $form];

        yield 'an entry that is none' => ["{\"format\":1,\"accepted\":[{$entry},\"a\"]}", $form];

        foreach (['"migration":"a"', '"server":"pgsql"', '"ran":"a"', '"now":"b"'] as $part) {
            [$name] = explode(':', $part);

            yield "{$name} is no text" => ['{"format":1,"accepted":[' . str_replace($part, "{$name}:1", $entry) . ']}', $form];

            yield "{$name} is not there" => ['{"format":1,"accepted":[' . str_replace($part, '"a":1', $entry) . ']}', $form];
        }
    }

    /** As of one that a person shortened. The two SQLs are there for people. */
    public function testItReadsAnEntryWithNoSqlAndKeepsWhatElseItHas(): void
    {
        $path = $this->folder->write('x.accepted.json', '{"format":1,"accepted":[{"migration":"a","server":"pgsql","checksums":{"ran":"a","now":"b"},"note":"by me"}]}');

        $accepted = Acceptances::load($path);
        $this->assertTrue($accepted->isSame('a', 'b'));
        $accepted->with($this->difference('20260101000000_a'))->write();

        $this->assertStringContainsString('"note": "by me"', (string) file_get_contents($path));
        $this->assertTrue(Acceptances::load($path)->isSame('a', 'b'));
    }

    /** One that gives other SQL now, of the same file. */
    private function difference(string $name, ?string $module = null, ?Dialect $server = null, string $body = self::BODY): Difference
    {
        putenv('MIGRATIONS_TEST=a/ç');
        $path = ($module === null ? 'migrations' : "modules/{$module}") . "/{$name}.php";
        $file = new MigrationFile($this->folder->migration($body, $path)->path, $module);
        $recorded = RecordedMigration::fromPlan(new PlannedMigration($file, self::target($server)));
        putenv('MIGRATIONS_TEST=b');
        $difference = $recorded->compare($file);
        $this->assertNotNull($difference);

        return $difference;
    }

    /** @param list<array{string, string}> $pairs */
    private static function accepting(array $pairs): Acceptances
    {
        return new Acceptances('a', array_map(static fn (array $pair): array => [
            'migration' => 'a',
            'server' => 'mariadb',
            'ran' => [],
            'now' => [],
            'checksums' => ['ran' => $pair[0], 'now' => $pair[1]],
        ], $pairs));
    }

    private static function target(?Dialect $dialect = null): Target
    {
        return new Target($dialect ?? new MariaDbDialect('12.3'));
    }
}
