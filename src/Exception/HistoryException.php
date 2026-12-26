<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown for a history that no migration runs by: it is not where it should be, it is not one that this
 * release reads, or it does not describe the database it is in.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class HistoryException extends RuntimeException {}
