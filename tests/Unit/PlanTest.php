<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\Migrations\Plan;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;

/**
 * @internal
 */
#[CoversClass(Plan::class)]
final class PlanTest extends TestCase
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

    public function testItHoldsEveryMigrationInTheOrderGiven(): void
    {
        $first = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", '20270101000000_b.php');
        $second = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 2');", '20260101000000_a.php');
        $target = new Target(new PostgresDialect('17'));

        $plan = new Plan($target, $first, $second);

        $this->assertSame($target, $plan->target);
        $this->assertSame([$first, $second], array_map(static fn (PlannedMigration $migration): object => $migration->file, $plan->migrations));
        $this->assertSame('SELECT 2', $plan->migrations[1]->steps[0]->statements[0]->sql);
    }

    public function testOneStepRefusedStopsTheWholePlan(): void
    {
        $good = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1');", '20260101000000_a.php');
        $bad = $this->folder->migration("yield new RawSql(pgsql: 'SELECT 1'); yield new RawSql(mariadb: 'SELECT 2');", '20270101000000_b.php');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("{$bad->path}, step 2: The raw SQL has nothing for PostgreSQL.");

        new Plan(new Target(new PostgresDialect('17')), $good, $bad);
    }

    public function testOneStepThatDropsStopsItToo(): void
    {
        $bad = $this->folder->migration("yield Table::alter('users')->dropColumn('name');");

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("{$bad->path}, step 1: It drops a column");

        new Plan(new Target(new PostgresDialect('17')), $bad);
    }

    public function testWithNothingPendingItIsEmpty(): void
    {
        $this->assertSame([], new Plan(new Target(new PostgresDialect('17')))->migrations);
        $this->assertSame([], new Plan(new Target(new MariaDbDialect('12.3')))->migrations);
    }

    #[DataProvider('tooOld')]
    public function testItRefusesAServerThatIsTooOld(Dialect $dialect, string $message): void
    {
        $this->expectException(UnsupportedTargetException::class);
        $this->expectExceptionMessageIs($message);

        new Plan(new Target($dialect));
    }

    /** @return iterable<string, array{Dialect, string}> */
    public static function tooOld(): iterable
    {
        yield 'MariaDB' => [new MariaDbDialect('11.8.9'), 'Migrations run on MariaDB from 12.3, and this server is 11.8.9.'];

        yield 'PostgreSQL' => [new PostgresDialect('16.4'), 'Migrations run on PostgreSQL from 17, and this server is 16.4.'];
    }
}
