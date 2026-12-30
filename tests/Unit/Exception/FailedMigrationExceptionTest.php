<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\State;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(FailedMigrationException::class)]
final class FailedMigrationExceptionTest extends TestCase
{
    public function testItSaysWhichOneItIsHowTheHistoryHasItAndWhatItFailedWith(): void
    {
        $file = new MigrationFile('20260101000000_a.php');
        $cause = new RuntimeException('no');

        $error = new FailedMigrationException('It failed.', $file, State::Stopped, $cause);

        $this->assertSame(['It failed.', $file, State::Stopped, $cause], [$error->getMessage(), $error->migration, $error->state, $error->getPrevious()]);
        $this->assertNull(new FailedMigrationException('It failed.', $file, null, $cause)->state);
    }

    public function testItSaysThatDownUndoesWhatIsThereOnlyWhenItIsTold(): void
    {
        $file = new MigrationFile('20260101000000_a.php');
        $cause = new RuntimeException('no');

        $this->assertFalse(new FailedMigrationException('It failed.', $file, State::Stopped, $cause)->isUndoable);
        $this->assertTrue(new FailedMigrationException('It failed.', $file, State::Stopped, $cause, true)->isUndoable);
    }
}
