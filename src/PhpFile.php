<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Utils\File;
use RuntimeException;
use Throwable;

use function get_debug_type;

/**
 * A PHP file that returns an object: a migration, or a policy.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class PhpFile
{
    /**
     * Includes the file, again on each call, and gives what it returns.
     *
     * @template T of object
     *
     * @param class-string<T>                $class     what the file has to return
     * @param class-string<RuntimeException> $exception what to throw when it does not
     *
     * @return T
     *
     * @throws RuntimeException the one given, with the file, and the line of it where an error came from
     */
    public static function load(string $path, string $class, string $exception): object
    {
        if (!File::isFile($path)) {
            throw new $exception("There is no file {$path}.");
        }

        // The whole path, as PHP gives it in errors. A path such as migrations.php would be looked for
        // in the include_path too.
        $file = File::realpath($path);

        try {
            // In a function of its own, so that the file sees no variable of this one, nor $this.
            $object = (static fn (string $path): mixed => require $path)($file);
        } catch (Throwable $error) {
            $line = self::line($file, $error);

            throw new $exception("{$path}, line {$line}: {$error->getMessage()}", previous: $error);
        }

        if (!$object instanceof $class) {
            throw new $exception("{$path} has to return a {$class}, and returned " . get_debug_type($object) . '.');
        }

        return $object;
    }

    /** The line of the file that led to an error, wherever it was thrown. */
    private static function line(string $file, Throwable $error): int
    {
        if ($error->getFile() !== $file) {
            foreach ($error->getTrace() as $call) {
                if (isset($call['file'], $call['line']) && $call['file'] === $file) {
                    return $call['line'];
                }
            }
        }

        return $error->getLine();
    }
}
