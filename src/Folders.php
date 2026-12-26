<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use InvalidArgumentException;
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
    /** What a new migration holds. It throws, so that nothing runs before its steps are written. */
    private const string TEMPLATE = <<<'PHP'
        <?php

        declare(strict_types=1);

        use Rak200\Migrations\Migration;
        use Rak200\SqlBuilder\Dialect\Dialect;

        return new class implements Migration {
            public function up(Dialect $dialect): iterable
            {
                throw new LogicException('This migration has no steps yet.');
            }
        };

        PHP;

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
                if ($module !== null && !File::isDir($folder)) {
                    continue;
                }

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
     * Writes a new migration, with no steps yet, that runs after every other one.
     *
     * It creates the folder of migrations, and not the one of a module: a name typed wrong would be a
     * module more.
     *
     * @param string      $name   what it does, such as `add_plan_to_users`. `AddPlanToUsers` gives the same
     * @param null|string $module the module it is for, where a folder has a `*`
     *
     * @throws InvalidArgumentException  when the name cannot be a migration's, or there is no such module
     * @throws InvalidMigrationException when the migrations that are there cannot be read
     */
    public function create(string $name, ?string $module = null): MigrationFile
    {
        $words = Str::toSnake($name);

        if (!Regex::matches('/^[a-z0-9_]+$/D', $words)) {
            throw new InvalidArgumentException("The name of a migration has letters with no accent, digits and _, such as add_plan_to_users; '{$name}' is not one.");
        }

        $folders = Arr::flatMap($this->patterns, $this->folders(...));
        $folder = Arr::findOrNull($folders, static fn (array $folder): bool => $folder[1] === $module)[0] ?? null;

        if ($folder === null) {
            $modules = Str::join(Arr::unique(Arr::flatMap($folders, static fn (array $folder): array => $folder[1] === null ? [] : [$folder[1]])), ', ');

            throw new InvalidArgumentException(
                ($module === null ? 'Say which module the migration is for.' : "There is no module '{$module}'.")
                . ($modules === '' ? ' The project has none.' : " The project has: {$modules}.")
            );
        }

        File::mkdir($folder);
        $version = Version::next(Arr::lastOrNull($this->migrations())?->version);
        $file = new MigrationFile(Path::join($folder, "{$version}_{$words}.php"), $module);
        File::write($file->path, self::TEMPLATE);

        return $file;
    }

    /**
     * The folders a pattern stands for, each with its module. Where a `*` names the module, its folder of
     * migrations may not be there.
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

            if ($module !== null && File::isDir(Path::join($parent, $entry))) {
                $folders[] = [Path::join($parent, $entry, $rest), $module];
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
