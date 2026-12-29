<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when what is pending is not what a person was shown any more, and so said yes to. Nothing ran.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class ChangedPlanException extends RuntimeException {}
