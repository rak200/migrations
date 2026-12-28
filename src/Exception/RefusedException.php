<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown for a run that is refused before anything ran, since something is not as it has to be. The message
 * says each reason.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class RefusedException extends RuntimeException {}
