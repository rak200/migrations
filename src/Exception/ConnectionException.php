<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown for a connection that no migration runs on: it failed, or it is to another database than the
 * one the project named.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class ConnectionException extends RuntimeException {}
