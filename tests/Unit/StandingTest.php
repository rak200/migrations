<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Standing;

use function array_filter;
use function array_values;

/**
 * @internal
 */
#[CoversClass(Standing::class)]
final class StandingTest extends TestCase
{
    public function testTheDatabaseHasNothingOfAPendingOne(): void
    {
        $this->assertSame(
            [Standing::Pending, Standing::Late, Standing::Renamed],
            array_values(array_filter(Standing::cases(), static fn (Standing $standing): bool => $standing->isPending()))
        );
    }
}
