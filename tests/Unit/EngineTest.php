<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Engine;

/**
 * @internal
 */
#[CoversClass(Engine::class)]
final class EngineTest extends TestCase
{
    public function testItKnowsTheOldestVersionOfEachEngine(): void
    {
        $this->assertSame('10.11', Engine::MariaDB->oldest());
        $this->assertSame('15', Engine::PostgreSQL->oldest());
    }
}
