<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Acceptances;
use Rak200\Migrations\Direction;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Reversal;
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
        $this->assertSame(RecordedSql::release(), $recorded->release);
    }

    public function testItRecordsTheFileThatWasRenderedAndNotOneThatCameLater(): void
    {
        $file = $this->folder->migration(self::BODY);
        $checksum = $file->checksum();
        $planned = new PlannedMigration($file, self::target());
        $this->folder->migration("yield new RawSql('SELECT 4');");

        $this->assertSame($checksum, RecordedMigration::fromPlan($planned)->fileChecksum);
    }

    public function testItRecordsWhatUndoesItTooWhenItIsGiven(): void
    {
        $planned = new PlannedMigration($this->folder->migration(self::BODY, down: "yield new RawSql('SELECT 0');"), self::target());

        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());

        $this->assertSame('{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"SELECT 0","parameters":[]}]]}', $recorded->downSql);
        $this->assertSame([['SELECT 0'], false, true], [self::sql($recorded->reversal()?->statements() ?? []), $recorded->reversal()?->inTransaction, $recorded->reversal()?->erases]);
        $this->assertSame([['SELECT 1', 'SELECT 2', 'SELECT 3'], ['SELECT 0']], [self::sql($recorded->statements(Direction::Up)), self::sql($recorded->statements(Direction::Down))]);
        // What applies it is the same with it and without.
        $this->assertEquals(RecordedMigration::fromPlan($planned), new RecordedMigration($recorded->target, $recorded->checksum, $recorded->fileChecksum, $recorded->sql, release: $recorded->release));
    }

    public function testNothingIsRecordedWhereNothingUndoesIt(): void
    {
        $planned = new PlannedMigration($this->folder->migration(self::BODY), self::target());

        foreach ([null, $planned->reversal(), new Reversal(reason: 'why')] as $reversal) {
            $recorded = RecordedMigration::fromPlan($planned, $reversal);

            $this->assertSame([null, null, []], [$recorded->downSql, $recorded->reversal(), $recorded->statements(Direction::Down)]);
        }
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

    /** Not even one that cannot be rendered: it says nothing of what ran. */
    public function testAnotherWayToUndoItIsNoDifference(): void
    {
        $recorded = $this->record(self::BODY);

        $this->assertNull($recorded->compare($this->folder->migration(self::BODY, down: 'yield 1;')));
    }

    /**
     * @param null|string $then the body of its `down()` when it was recorded, or null for none
     * @param string      $up   the body of its `up()` now
     * @param null|string $down the same, of its `down()`
     */
    #[DataProvider('renewals')]
    public function testItSaysWhatThereIsToRecordAgain(?string $then, string $up, ?string $down, bool $isNew): void
    {
        $planned = new PlannedMigration($this->folder->migration(self::BODY, down: $then), new Target(new MariaDbDialect('12.3.1')));
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());
        $file = $this->folder->migration($up, down: $down);

        $renewed = $recorded->renewed($file, $target = self::target(), true, new Acceptances());

        if (!$isNew) {
            $this->assertNull($renewed);

            return;
        }

        $now = new PlannedMigration($file, $target);
        $this->assertEquals(RecordedMigration::fromPlan($now, $now->reversal()), $renewed);
        $this->assertSame([$target, $recorded->checksum], [$renewed?->target, $renewed?->checksum]);
    }

    /** @return iterable<string, array{?string, string, ?string, bool}> */
    public static function renewals(): iterable
    {
        [$one, $other] = ["yield new RawSql('SELECT 0');", "yield new RawSql('SELECT 9');"];

        yield 'a down() written since' => [null, self::BODY, $one, true];

        yield 'another one' => [$one, self::BODY, $other, true];

        yield 'one that is not there any more' => [$one, self::BODY, null, true];

        yield 'the same' => [$one, self::BODY . ' // Again.', $one, false];

        yield 'none, as before' => [null, self::BODY, null, false];

        yield 'other SQL to apply it too' => [$one, "yield new RawSql('SELECT 1');", $other, false];

        yield 'no SQL to apply it' => [$one, 'yield 1;', $other, false];
    }

    /** With the rule off, a server cuts a value that does not fit, so the same `down()` can erase data. */
    public function testWhetherTheServerIsStrictIsAPartOfWhatIsRecordedAgain(): void
    {
        $column = "Column::create('note', DataType::Int)";
        $file = $this->folder->migration(self::BODY, down: "yield Table::alter('users')->modifyColumn({$column}->nullable(false), {$column});");
        $planned = new PlannedMigration($file, $target = self::target());
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());

        $this->assertNull($recorded->renewed($file, $target, true, new Acceptances()));
        $this->assertSame([false, true], [$recorded->reversal()?->erases, $recorded->renewed($file, $target, false, new Acceptances())?->reversal()?->erases]);
    }

    /** What ran is there still, and what undoes it can be written after the project accepted the other. */
    public function testWithOtherSqlAcceptedOnlyWhatUndoesItIsRecordedAgain(): void
    {
        $body = "yield new RawSql(getenv('MIGRATIONS_TEST') === false ? 'SELECT 1' : 'SELECT 2');";
        $of = $this->record($body, new Target(new MariaDbDialect('12.3.1')));
        $recorded = new RecordedMigration($of->target, $of->checksum, $of->fileChecksum, $of->sql, release: '0.20.0');
        $file = $this->folder->migration($body);
        putenv('MIGRATIONS_TEST=1');
        $difference = $recorded->compare($file);
        $this->assertNotNull($difference);
        $accepted = new Acceptances()->with($difference);

        $this->assertSame([false, true], [$recorded->isOf($file, new Acceptances()), $recorded->isOf($file, $accepted)]);
        $this->assertNull($recorded->renewed($file, self::target(), true, $accepted), 'Nothing undid it, and nothing does.');

        $file = $this->folder->migration($body, down: "yield new RawSql('SELECT 0');");

        $this->assertNull($recorded->renewed($file, self::target(), true, new Acceptances()));
        $this->assertEquals(
            new RecordedMigration(self::target(), $of->checksum, $file->checksum(), $of->sql, '{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"SELECT 0","parameters":[]}]]}', '0.20.0'),
            $recorded->renewed($file, self::target(), true, $accepted)
        );
    }

    public function testItIsOfAFileThatGivesItsSql(): void
    {
        $recorded = $this->record(self::BODY);

        $this->assertTrue($recorded->isOf($this->folder->migration(self::BODY . ' // Again.'), new Acceptances()));
        $this->assertFalse($recorded->isOf($this->folder->migration('yield 1;'), new Acceptances()));
    }

    public function testADownThatCannotBeRenderedIsNotRecordedAgain(): void
    {
        $recorded = $this->record(self::BODY);
        $file = $this->folder->migration(self::BODY, down: 'yield 1;');

        $this->expectExceptionObject(new InvalidMigrationException("{$file->path}, step 1 of down(): A step is a builder of a statement, or a RawSql, and this is int."));

        $recorded->renewed($file, self::target(), true, new Acceptances());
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
        $this->assertSame($recorded, $difference->recorded);
        $this->assertEquals(RecordedMigration::fromPlan(new PlannedMigration($file, $recorded->target)), $difference->rendered);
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
        $this->assertSame([[], $recorded, null], [$sameFile->now, $sameFile->recorded, $sameFile->rendered]);
        $this->assertStringContainsString('Its placeholders and its values do not match', (string) $sameFile->error?->getMessage());
        $this->assertTrue($edited?->edited);
        $this->assertStringStartsWith("{$file->path}, line 18: syntax error", (string) $edited->error?->getMessage());
    }

    public function testItIsRenderedForTheServerOfThen(): void
    {
        $body = "yield new RawSql(\"SELECT '{\$dialect->version}'\");";
        $recorded = $this->record($body, new Target(new MariaDbDialect('12.3.4')));

        $this->assertNull($recorded->compare($this->folder->migration($body)));
        $this->assertSame(["SELECT '12.3.4'"], self::sql($recorded->statements()));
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
