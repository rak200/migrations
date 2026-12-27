<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown for a database where another run is going on. The message says whose it is, and nothing ran.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class BusyException extends RuntimeException {}
