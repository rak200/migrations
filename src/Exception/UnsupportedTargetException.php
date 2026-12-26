<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown for a server that migrations do not run on: another engine, a version too old, or one that is not known.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class UnsupportedTargetException extends RuntimeException {}
