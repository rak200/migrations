<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Direction;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Resolution;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

/**
 * @internal
 */
#[CoversClass(Resolution::class)]
final class ResolutionTest extends TestCase
{
    /** @param null|array{Direction, State} $attempt how the last attempt went, or null when there was none */
    #[DataProvider('attempts')]
    public function testOnlyTheReversalIsNewWhenTheHistoryAndThePersonSayThatItIsApplied(?array $attempt, bool $isApplied, bool $expected): void
    {
        $recorded = new RecordedMigration(new Target(new PostgresDialect('18.7')), 'a', 'b', '{}');
        $last = $attempt === null ? null : new Attempt(1, null, new Version('20261226120000'), 'add_plans', ...[...$attempt, 1, $recorded, 2, 2, null, new DateTimeImmutable(), null]);

        $this->assertSame($expected, new Resolution(new MigrationFile('20261226120000_add_plans.php'), $last, $isApplied, $recorded)->isOnlyReversal());
    }

    /** @return iterable<string, array{null|array{Direction, State}, bool, bool}> */
    public static function attempts(): iterable
    {
        yield 'applied, as the person says' => [[Direction::Up, State::Done], true, true];

        yield 'applied, and the person says that it is not' => [[Direction::Up, State::Done], false, false];

        yield 'stopped halfway' => [[Direction::Up, State::Stopped], true, false];

        yield 'undone' => [[Direction::Down, State::Done], true, false];

        yield 'never there' => [null, true, false];
    }
}
