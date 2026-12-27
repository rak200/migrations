<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Run;

use function str_repeat;

/**
 * @internal
 */
#[CoversClass(Run::class)]
final class RunTest extends TestCase
{
    #[TestWith(['deployer', '10.0.0.5', 'deployer from 10.0.0.5, in session 61'])]
    #[TestWith(['deployer', null, 'deployer, in session 61'])]
    #[TestWith([null, null, 'another user of the server, in session 61'])]
    #[TestWith([null, '10.0.0.5', 'another user of the server from 10.0.0.5, in session 61'])]
    public function testItSaysWhoseItIs(?string $user, ?string $host, string $owner): void
    {
        $this->assertSame($owner, new Run(61, $user, $host)->owner());
    }

    public function testNothingIsKnownOfItUntilTheServerSaysIt(): void
    {
        $run = new Run(61);

        $this->assertSame([false, null, null, 0.0, false], [$run->isShown, $run->sql, $run->statement, $run->seconds, $run->waits]);
    }

    #[TestWith([0.9, '0 s'])]
    #[TestWith([119.9, '119 s'])]
    #[TestWith([120.0, '2 min'])]
    #[TestWith([7259.0, '120 min'])]
    public function testItSaysHowLongItsStatementHasTaken(float $seconds, string $time): void
    {
        $this->assertSame($time, new Run(61, seconds: $seconds)->time());
    }

    #[DataProvider('statements')]
    public function testItSaysTheStartOfItsStatementOnOneLine(?string $sql, string $summary): void
    {
        $this->assertSame($summary, new Run(61, sql: $sql)->summary());
    }

    /** @return iterable<string, array{?string, string}> */
    public static function statements(): iterable
    {
        yield 'none' => [null, ''];

        yield 'with lines' => ["\n  ALTER TABLE t\n\t\tADD a INT\n", 'ALTER TABLE t ADD a INT'];

        yield 'as long as a line' => ['SELECT ' . str_repeat('é', 93), 'SELECT ' . str_repeat('é', 93)];

        yield 'longer' => ['SELECT ' . str_repeat('é', 94), 'SELECT ' . str_repeat('é', 92) . '…'];

        yield 'with what a terminal would obey' => ["SELECT '\e[2J'", "SELECT '\\u{1B}[2J'"];
    }
}
