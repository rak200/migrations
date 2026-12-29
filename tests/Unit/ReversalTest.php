<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Reversal;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

/**
 * @internal
 */
#[CoversClass(Reversal::class)]
final class ReversalTest extends TestCase
{
    public function testItGivesEveryStatementOfItsSteps(): void
    {
        [$first, $second, $third] = [new PreparedStatement('SELECT 1'), new PreparedStatement('SELECT 2'), new PreparedStatement('SELECT 3')];

        $this->assertSame([$first, $second, $third], new Reversal([[$first, $second], [], [$third]])->statements());
        $this->assertSame([], new Reversal()->statements());
    }

    public function testOneWithAReasonSaysNothingElse(): void
    {
        $reversal = new Reversal(reason: 'It has no way back.');

        $this->assertSame([[], false, false, 'It has no way back.'], [$reversal->steps, $reversal->inTransaction, $reversal->erases, $reversal->reason]);
    }
}
