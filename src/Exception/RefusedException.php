<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use Rak200\Migrations\Acceptances;
use Rak200\Migrations\Resolver;
use RuntimeException;

/**
 * Thrown for a run that is refused before anything ran, for what a {@see Resolver} will not record, or for
 * what {@see Acceptances} do not take, since something is not as it has to be. The message says each reason.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class RefusedException extends RuntimeException {}
