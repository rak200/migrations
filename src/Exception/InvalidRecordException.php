<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when what was recorded of a migration cannot be read.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class InvalidRecordException extends RuntimeException {}
