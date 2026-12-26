<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when a command cannot be as it was typed, before anything runs.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class InvalidCommandException extends RuntimeException {}
