<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use Rak200\Migrations\State;
use RuntimeException;
use Throwable;

/**
 * Thrown when a migration fails. The ones before it stay, and the ones after it did not run. The message
 * says where it failed, and what is left of it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class FailedMigrationException extends RuntimeException
{
    /** Takes the message, the state, and the error that it failed with. */
    public function __construct(
        string $message,
        /**
         * How the history has it: failed when it left nothing, and stopped when a part of it is there, or can
         * be. Running when the history could not be written, and null when it says nothing of it.
         */
        public readonly ?State $state,
        Throwable $previous
    ) {
        parent::__construct($message, previous: $previous);
    }
}
