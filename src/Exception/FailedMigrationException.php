<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use Rak200\Migrations\Attempt;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Reverter;
use Rak200\Migrations\State;
use RuntimeException;
use Throwable;

/**
 * Thrown when a migration fails, or what undoes one does. What ran before it stays as it is, and what comes
 * after it did not run. The message says where it failed, and what is left of it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class FailedMigrationException extends RuntimeException
{
    /** Takes the message, the migration, the state, and the error that it failed with. */
    public function __construct(
        string $message,
        /** Which one it is: its file, or its last attempt when it was going to be undone. */
        public readonly Attempt|MigrationFile $migration,
        /**
         * How the history has it: failed when nothing of the attempt is left, and stopped when a part of it is
         * there, or can be. Running when the history could not be written, and null when it says nothing of it.
         */
        public readonly ?State $state,
        Throwable $previous,
        /**
         * Whether a {@see Reverter} undoes what is there of it: it stopped between two steps, something undoes
         * each of the ones that ran, and the environment is for development.
         */
        public readonly bool $isUndoable = false
    ) {
        parent::__construct($message, previous: $previous);
    }
}
