<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when what a person was shown, and said yes to, is not so any more. Nothing ran, and nothing was
 * recorded.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class ChangedPlanException extends RuntimeException {}
