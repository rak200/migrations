<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_map;
use function hash;
use function putenv;

/**
 * @internal
 */
#[CoversClass(RecordedMigration::class)]
final class RecordedMigrationTest extends TestCase
{
    private const string BODY = "yield new RawSql('SELECT 1'); yield new RawSql(['SELECT 2', 'SELECT 3']);";

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
        putenv('MIGRATIONS_TEST');
    }

    public function testItRecordsWhatIsGoingToRun(): void
    {
        $file = $this->folder->migration(self::BODY);
        $target = self::target();

        $recorded = RecordedMigration::fromPlan(new PlannedMigration($file, $target));

        $this->assertSame($target, $recorded->target);
        $this->assertSame(hash('sha256', "[\"SELECT 1\"]\n[\"SELECT 2\"]\n[\"SELECT 3\"]"), $recorded->checksum);
        $this->assertSame($file->checksum(), $recorded->fileChecksum);
        $this->assertSame(
            '{"format":1,"steps":[[{"sql":"SELECT 1","parameters":[]}],[{"sql":"SELECT 2","parameters":[]},{"sql":"SELECT 3","parameters":[]}]]}',
            $recorded->sql
        );
        $this->assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], self::sql($recorded->statements()));
    }

    public function testItRecordsTheFileThatWasRenderedAndNotOneThatCameLater(): void
    {
        $file = $this->folder->migration(self::BODY);
        $checksum = $file->checksum();
        $planned = new PlannedMigration($file, self::target());
        $this->folder->migration("yield new RawSql('SELECT 4');");

        $this->assertSame($checksum, RecordedMigration::fromPlan($planned)->fileChecksum);
    }

    #[DataProvider('same')]
    public function testTheSameSqlIsNoDifference(string $body): void
    {
        $recorded = $this->record(self::BODY);

        $this->assertNull($recorded->compare($this->folder->migration($body)));
    }

    /** @return iterable<string, array{string}> */
    public static function same(): iterable
    {
        yield 'the same file' => [self::BODY];

        yield 'an edit that gives it' => ["yield new RawSql(mariadb: ['SELECT 1', 'SELECT 2', 'SELECT 3'], pgsql: []); // all in one step"];
    }

    public function testAnEditThatGivesOtherSqlIsADifference(): void
    {
        $recorded = $this->record(self::BODY);
        $file = $this->folder->migration("yield new RawSql('SELECT 1'); yield new RawSql('SELECT 4');");

        $difference = $recorded->compare($file);

        $this->assertNotNull($difference);
        $this->assertSame($file, $difference->file);
        $this->assertTrue($difference->edited);
        $this->assertSame(['SELECT 2', 'SELECT 3'], self::sql($difference->ran));
        $this->assertSame(['SELECT 4'], self::sql($difference->now));
        $this->assertNull($difference->error);
    }

    public function testTheSameFileCanGiveOtherSql(): void
    {
        $body = "yield new RawSql(getenv('MIGRATIONS_TEST') === false ? 'SELECT 1' : 'SELECT 2');";
        $recorded = $this->record($body);
        putenv('MIGRATIONS_TEST=1');

        $difference = $recorded->compare($this->folder->migration($body));

        $this->assertNotNull($difference);
        $this->assertFalse($difference->edited);
        $this->assertSame(['SELECT 1'], self::sql($difference->ran));
        $this->assertSame(['SELECT 2'], self::sql($difference->now));
    }

    public function testAFileThatNoLongerRendersIsADifferenceToo(): void
    {
        $body = "yield new RawSql(getenv('MIGRATIONS_TEST') === false ? 'SELECT 1' : 'SELECT ?');";
        $recorded = $this->record($body);
        putenv('MIGRATIONS_TEST=1');

        $sameFile = $recorded->compare($this->folder->migration($body));
        $edited = $recorded->compare($file = $this->folder->migration('yield new RawSql(;'));

        $this->assertFalse($sameFile?->edited);
        $this->assertSame(['SELECT 1'], self::sql($sameFile->ran));
        $this->assertSame([], $sameFile->now);
        $this->assertStringContainsString('Its placeholders and its values do not match', (string) $sameFile->error?->getMessage());
        $this->assertTrue($edited?->edited);
        $this->assertStringStartsWith("{$file->path}: syntax error", (string) $edited->error?->getMessage());
    }

    public function testItIsRenderedForTheServerOfThen(): void
    {
        // The library runs on no server this old, and what ran on one is still compared.
        $body = "yield new RawSql(\"SELECT '{\$dialect->version}'\");";
        $recorded = $this->record($body, new Target(new MariaDbDialect('10.6.1')));

        $this->assertNull($recorded->compare($this->folder->migration($body)));
        $this->assertSame(["SELECT '10.6.1'"], self::sql($recorded->statements()));
    }

    public function testWhatRanCanHaveDroppedSomething(): void
    {
        $body = "yield Table::alter('users')->dropColumn('name');";

        $this->assertNull($this->record($body)->compare($this->folder->migration($body)));
    }

    private function record(string $body, ?Target $target = null): RecordedMigration
    {
        return RecordedMigration::fromPlan(new PlannedMigration($this->folder->migration($body), $target ?? self::target()));
    }

    /**
     * @param list<PreparedStatement> $statements
     *
     * @return list<string>
     */
    private static function sql(array $statements): array
    {
        return array_map(static fn (PreparedStatement $statement): string => $statement->sql, $statements);
    }

    private static function target(): Target
    {
        return new Target(new MariaDbDialect('12.3'));
    }
}
