<?php

declare(strict_types=1);

namespace Rak200\Migrations\Exception;

use RuntimeException;

/**
 * Thrown when a project's policy file cannot be read, or something in it is missing or cannot be.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class InvalidPolicyException extends RuntimeException {}
