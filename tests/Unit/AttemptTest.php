<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Direction;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

/**
 * @internal
 */
#[CoversClass(Attempt::class)]
final class AttemptTest extends TestCase
{
    #[DataProvider('ends')]
    public function testAMigrationIsAppliedWhenAllOfItRanAndNothingOfItWasUndone(Direction $direction, State $state, bool $applied): void
    {
        $this->assertSame($applied, self::ended($direction, $state)->isApplied());
    }

    /** @return iterable<string, array{Direction, State, bool}> */
    public static function ends(): iterable
    {
        yield 'applied' => [Direction::Up, State::Done, true];

        yield 'not applied' => [Direction::Up, State::Failed, false];

        yield 'applied in part' => [Direction::Up, State::Stopped, false];

        yield 'being applied' => [Direction::Up, State::Running, false];

        yield 'undone' => [Direction::Down, State::Done, false];

        yield 'not undone' => [Direction::Down, State::Failed, true];

        yield 'undone in part' => [Direction::Down, State::Stopped, false];

        yield 'being undone' => [Direction::Down, State::Running, false];
    }

    #[DataProvider('states')]
    public function testItIsHalfwayUntilSomethingSaysThatAllOfItRanOrNone(State $state, bool $halfway): void
    {
        $this->assertSame([$halfway, $halfway], [self::ended(Direction::Up, $state)->isHalfway(), self::ended(Direction::Down, $state)->isHalfway()]);
    }

    /** @return iterable<string, array{State, bool}> */
    public static function states(): iterable
    {
        yield 'it began' => [State::Running, true];

        yield 'it left a part' => [State::Stopped, true];

        yield 'all of it ran' => [State::Done, false];

        yield 'it left nothing' => [State::Failed, false];
    }

    private static function ended(Direction $direction, State $state): Attempt
    {
        $recorded = new RecordedMigration(new Target(new PostgresDialect('18.7')), 'a', 'b', '{}');

        return new Attempt(1, null, new Version('20261226120000'), 'add_plans', $direction, $state, 1, $recorded, null, 2, 2, null, new DateTimeImmutable(), null);
    }
}
