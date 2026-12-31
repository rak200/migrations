<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Difference;
use Rak200\Migrations\Direction;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\MigrationStatus;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Standing;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

/**
 * @internal
 */
#[CoversClass(MigrationStatus::class)]
final class MigrationStatusTest extends TestCase
{
    #[DataProvider('lines')]
    public function testItsLineSaysWhereItStandsAndWhatBecameOfItsLastAttempt(string $line, Standing $standing, ?Attempt $attempt): void
    {
        $this->assertSame($line, (string) new MigrationStatus($standing, 'blog/20260101000000_a', null, $attempt));
    }

    /** @return iterable<string, array{string, Standing, ?Attempt}> */
    public static function lines(): iterable
    {
        yield 'it never ran' => ['pending                        blog/20260101000000_a', Standing::Pending, null];

        yield 'it ran' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a', Standing::Applied, self::ran(State::Done)];

        yield 'it was not undone' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a (undoing it failed)', Standing::Applied, self::ran(State::Failed, Direction::Down)];

        yield 'the server did not undo it' => ['edited   2026-12-26 14:18 UTC  blog/20260101000000_a (undoing it failed, with the error 12\u{A}05)', Standing::Edited, self::ran(State::Failed, Direction::Down, "12\n05")];

        yield 'it stopped halfway' => ['stopped  2026-12-26 14:18 UTC  blog/20260101000000_a', Standing::Stopped, self::ran(State::Stopped, code: '1205')];

        yield 'it stopped halfway while it was undone' => ['stopped  2026-12-26 14:18 UTC  blog/20260101000000_a (undoing it)', Standing::Stopped, self::ran(State::Stopped, Direction::Down, '1205')];

        yield 'a run is at it' => ['running  2026-12-26 14:18 UTC  blog/20260101000000_a', Standing::Running, self::ran(State::Running)];

        yield 'a run undoes it' => ['running  2026-12-26 14:18 UTC  blog/20260101000000_a (undoing it)', Standing::Running, self::ran(State::Running, Direction::Down)];

        yield 'it was undone' => ['pending  2026-12-26 14:18 UTC  blog/20260101000000_a (undone)', Standing::Pending, self::ran(State::Done, Direction::Down)];

        yield 'it failed' => ['late     2026-12-26 14:18 UTC  blog/20260101000000_a (failed)', Standing::Late, self::ran(State::Failed)];

        yield 'it failed on the server' => ['renamed  2026-12-26 14:18 UTC  blog/20260101000000_a (failed, with the error 12\u{A}05)', Standing::Renamed, self::ran(State::Failed, code: "12\n05")];

        yield 'a person said that the database has it' => ['edited   2026-12-26 14:18 UTC  blog/20260101000000_a (recorded by resolve)', Standing::Edited, self::ran(State::Done, flags: ['NoDrop off', 'resolve'])];

        yield 'a person said that it does not' => ['pending  2026-12-26 14:18 UTC  blog/20260101000000_a (undone, recorded by resolve)', Standing::Pending, self::ran(State::Done, Direction::Down, flags: ['resolve'])];

        yield 'a person said that the database is older' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a (recorded by baseline)', Standing::Applied, self::ran(State::Done, flags: ['NoDrop off', 'baseline'])];

        yield 'a person said that the older database never had it' => ['pending  2026-12-26 14:18 UTC  blog/20260101000000_a (recorded by baseline)', Standing::Pending, self::ran(State::Done, Direction::Down, flags: ['baseline'])];

        yield 'a run that was given something' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a', Standing::Applied, self::ran(State::Done, flags: ['NoDrop off'])];
    }

    /** For the others that have one, the standing says it. */
    #[DataProvider('differences')]
    public function testItsLineSaysWhenTheProjectAcceptsOtherSql(string $line, Standing $standing, Attempt $attempt): void
    {
        $difference = new Difference(new MigrationFile('blog/20260101000000_a.php'), false, new RecordedMigration($attempt->recorded->target, 'a', 'b', '{"format":1,"steps":[]}'), null);

        $this->assertSame($line, (string) new MigrationStatus($standing, 'blog/20260101000000_a', null, $attempt, difference: $difference));
    }

    /** @return iterable<string, array{string, Standing, Attempt}> */
    public static function differences(): iterable
    {
        yield 'accepted' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a (other SQL now, accepted)', Standing::Applied, self::ran(State::Done)];

        yield 'accepted, and recorded by a person' => ['applied  2026-12-26 14:18 UTC  blog/20260101000000_a (recorded by resolve, other SQL now, accepted)', Standing::Applied, self::ran(State::Done, flags: ['resolve'])];

        yield 'not accepted' => ['changed  2026-12-26 14:18 UTC  blog/20260101000000_a', Standing::Changed, self::ran(State::Done)];
    }

    /** @param list<string> $flags */
    private static function ran(State $state, Direction $direction = Direction::Up, ?string $code = null, array $flags = []): Attempt
    {
        $recorded = new RecordedMigration(new Target(new PostgresDialect('18.7')), 'a', 'b', '{}');

        return new Attempt(1, 'blog', new Version('20260101000000'), 'a', $direction, $state, 1, $recorded, 2, 1, $code, new DateTimeImmutable('2026-12-26 14:18:59.9', new DateTimeZone('UTC')), null, $flags);
    }
}
