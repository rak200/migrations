<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when a file or a folder of migrations is not what it has to be. The message names it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class InvalidMigrationException extends RuntimeException {}
