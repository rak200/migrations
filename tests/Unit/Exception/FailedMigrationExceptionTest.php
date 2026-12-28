<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\State;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(FailedMigrationException::class)]
final class FailedMigrationExceptionTest extends TestCase
{
    public function testItSaysHowTheHistoryHasItAndWhatItFailedWith(): void
    {
        $cause = new RuntimeException('no');

        $error = new FailedMigrationException('It failed.', State::Stopped, $cause);

        $this->assertSame(['It failed.', State::Stopped, $cause], [$error->getMessage(), $error->state, $error->getPrevious()]);
        $this->assertNull(new FailedMigrationException('It failed.', null, $cause)->state);
    }
}
