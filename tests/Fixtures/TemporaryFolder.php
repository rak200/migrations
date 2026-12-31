<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use FilesystemIterator;
use Rak200\Migrations\Migration;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Policy;
use Rak200\Migrations\ReversibleMigration;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;

/** A folder of a test's own, removed with what it holds. */
final readonly class TemporaryFolder
{
    /** What a file holds when the test does not say: a migration with no steps. */
    public const string MIGRATION = <<<'PHP'
        <?php

        return new class implements Rak200\Migrations\Migration {
            public function up(Rak200\SqlBuilder\Dialect\Dialect $dialect): iterable
            {
                return [];
            }
        };
        PHP;

    public string $path;

    public function __construct(string $prefix = 'migrations-')
    {
        $this->path = str_replace('\\', '/', sys_get_temp_dir()) . '/' . $prefix . bin2hex(random_bytes(8));
        mkdir($this->path);
    }

    /** Writes a file, with the folders it is in, and gives its path. */
    public function write(string $file, string $content = self::MIGRATION): string
    {
        $path = "{$this->path}/{$file}";
        $this->mkdir(dirname($file));
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Writes a migration whose `up()` has the body given, with what it may need imported.
     *
     * @param class-string<Migration> $interface what it implements
     * @param null|string             $down      the body of its `down()`, or null when it has none
     */
    public function migration(string $body, string $file = '20261216143000_a.php', string $interface = Migration::class, ?string $down = null): MigrationFile
    {
        if ($down !== null) {
            $interface .= ', ' . ReversibleMigration::class;
            $down = "\n\n    public function down(Dialect \$dialect): iterable\n    {\n        {$down}\n    }";
        }

        return new MigrationFile($this->write($file, <<<PHP
            <?php

            use Rak200\\Migrations\\RawSql;
            use Rak200\\SqlBuilder\\Common\\Expr;
            use Rak200\\SqlBuilder\\Ddl;
            use Rak200\\SqlBuilder\\Ddl\\Column;
            use Rak200\\SqlBuilder\\Ddl\\Enum\\DataType;
            use Rak200\\SqlBuilder\\Ddl\\Index;
            use Rak200\\SqlBuilder\\Ddl\\Table;
            use Rak200\\SqlBuilder\\Dialect\\Dialect;
            use Rak200\\SqlBuilder\\Dml\\Insert;
            use Rak200\\SqlBuilder\\Dml\\Select;
            use Rak200\\SqlBuilder\\Dml\\Update;

            return new class implements {$interface} {
                public function up(Dialect \$dialect): iterable
                {
                    {$body}
                }{$down}
            };
            PHP));
    }

    /**
     * Writes the policy file of a project that accepts some SQL in the place of what ran, and gives the policy.
     *
     * @param string $ran   the checksum of what ran
     * @param string $now   the same, of what is accepted in its place
     * @param string $calls what its policy file calls
     */
    public function accepting(string $ran, string $now, string $calls): Policy
    {
        $this->write('policy.accepted.json', "{\"format\":1,\"accepted\":[{\"migration\":\"a\",\"server\":\"mariadb\",\"checksums\":{\"ran\":\"{$ran}\",\"now\":\"{$now}\"}}]}");

        return Policy::load($this->write('policy.php', "<?php\n\nreturn Rak200\\Migrations\\Policy::create(){$calls};"));
    }

    public function mkdir(string $folder): void
    {
        if (!is_dir("{$this->path}/{$folder}")) {
            mkdir("{$this->path}/{$folder}", recursive: true);
        }
    }

    public function remove(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->path);
    }
}
