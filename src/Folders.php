<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Arr;
use Rak200\Utils\File;
use Rak200\Utils\Path;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

use function scandir;

/**
 * The folders a project keeps its migrations in.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Folders
{
    /** @var list<string> */
    private array $patterns;

    /**
     * Takes the folders, and reads none of them yet.
     *
     * @param string $root      the folder the patterns start from
     * @param string $pattern   a folder, such as `migrations`, or `src/modules/*\/migrations`, where
     *                          the one `*` stands for the name of a module
     * @param string ...$others more of them
     *
     * @throws InvalidMigrationException when a pattern has more than one `*`
     */
    public function __construct(private string $root, string $pattern, string ...$others)
    {
        $this->patterns = Arr::map([$pattern, ...Arr::values($others)], static function (string $pattern): string {
            if (Str::count($pattern, '*') > 1) {
                throw new InvalidMigrationException(
                    "A pattern of folders takes one *, which names the module; '{$pattern}' has more."
                );
            }

            return Str::replace($pattern, '\\', '/');
        });
    }

    /**
     * Every migration, in the order they run: by version, and by module where two have the same.
     *
     * Only files that end in `.php` count, and those in a folder inside these are not seen. A module
     * with no folder of migrations is skipped.
     *
     * @return list<MigrationFile>
     *
     * @throws InvalidMigrationException when a folder is missing, a file's name is not a
     *                                   migration's, or two files are the same migration
     */
    public function migrations(): array
    {
        $files = [];
        $paths = [];

        foreach ($this->patterns as $pattern) {
            foreach ($this->folders($pattern) as [$folder, $module]) {
                foreach ($this->entries($folder) as $entry) {
                    $path = Path::join($folder, $entry);

                    if (Str::lower(Path::ext($entry)) !== 'php' || !File::isFile($path)) {
                        continue;
                    }

                    $file = new MigrationFile($path, $module);
                    // A slash cannot be in a module's name, so the key is one migration's alone.
                    $key = "{$file->version}/{$module}";

                    if (Arr::hasKey($paths, $path)) {
                        throw new InvalidMigrationException("Two patterns of folders find {$path}.");
                    }

                    if (Arr::hasKey($files, $key)) {
                        throw new InvalidMigrationException(
                            "Two migrations have the version {$file->version}: {$files[$key]->path} and {$path}."
                        );
                    }

                    $paths[$path] = $path;
                    $files[$key] = $file;
                }
            }
        }

        return Arr::values(Arr::sortKeys($files));
    }

    /**
     * The folders a pattern stands for, each with its module.
     *
     * @return list<array{string, ?string}>
     */
    private function folders(string $pattern): array
    {
        $match = Regex::matchOrNull('~^(.*/)?([^/]*)\*([^/]*)(.*)$~s', $pattern);

        if ($match === null) {
            return [[$this->path($pattern), null]];
        }

        [, $parent, $start, $end, $rest] = $match;
        $parent = $this->path($parent);
        $name = '/^' . Regex::quote($start) . '(.+)' . Regex::quote($end) . '$/Ds';
        $folders = [];

        foreach ($this->entries($parent) as $entry) {
            $module = Regex::matchOrNull($name, $entry)[1] ?? null;
            $folder = Path::join($parent, $entry, $rest);

            if ($module !== null && File::isDir($folder)) {
                $folders[] = [$folder, $module];
            }
        }

        return $folders;
    }

    /**
     * The names in a folder, but for the hidden ones.
     *
     * With scandir() and not a glob, which reads a `[` in the path as a pattern, and finds nothing.
     *
     * @return list<string>
     *
     * @throws InvalidMigrationException when there is no such folder
     */
    private function entries(string $folder): array
    {
        $entries = File::isDir($folder) ? scandir($folder) : false;

        if ($entries === false) {
            throw new InvalidMigrationException("There is no folder {$folder}, or it cannot be read.");
        }

        return Arr::values(Arr::filter($entries, static fn (string $entry): bool => !Str::startsWith($entry, '.')));
    }

    /** A folder of a pattern, from the root unless it is absolute. */
    private function path(string $folder): string
    {
        return Path::isAbsolute($folder) ? Path::normalize($folder) : Path::join($this->root, $folder);
    }
}
