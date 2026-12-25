<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Folders;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;

use function array_map;

/**
 * @internal
 */
#[CoversClass(Folders::class)]
final class FoldersTest extends TestCase
{
    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testItGivesTheMigrationsOfOneFolderInOrder(): void
    {
        $this->folder->write('migrations/20261216143000_b.php');
        $this->folder->write('migrations/20251216143000_c.php');
        $this->folder->write('migrations/20270101000000_a.php');

        $files = new Folders($this->folder->path, 'migrations')->migrations();

        $this->assertSame(['c', 'b', 'a'], array_map(static fn (MigrationFile $file): string => $file->name, $files));
        $this->assertSame("{$this->folder->path}/migrations/20251216143000_c.php", $files[0]->path);
        $this->assertNull($files[0]->module);
    }

    public function testTheStarNamesTheModuleAndOneVersionCanBeInTwo(): void
    {
        $this->folder->write('src/modules/shop/migrations/20261216143000_a.php');
        $this->folder->write('src/modules/blog/migrations/20261216143000_b.php');
        $this->folder->write('src/modules/shop/migrations/20250101000000_c.php');
        $this->folder->mkdir('src/modules/empty');

        $this->assertSame(
            [['shop', 'c'], ['blog', 'b'], ['shop', 'a']],
            $this->found('src/modules/*/migrations')
        );
    }

    public function testTheModuleIsOnlyWhatTheStarStandsFor(): void
    {
        $this->folder->write('mod-a.b-src/20261216143000_a.php');
        $this->folder->write('mod-src/20261216143000_none.php');
        $this->folder->write('xmod-c-src/20261216143000_none.php');
        $this->folder->write('mod-c-srcx/20261216143000_none.php');
        $this->folder->write('mod-d-src', 'a file, and not a folder');

        $this->assertSame([['a.b', 'a']], $this->found('mod-*-src'));
    }

    public function testAProjectsOwnFolderComesBeforeTheModulesOfTheSameVersion(): void
    {
        $this->folder->write('modules/blog/20261216143000_b.php');
        $this->folder->write('migrations/20261216143000_a.php');

        $this->assertSame([[null, 'a'], ['blog', 'b']], $this->found('modules/*', 'migrations'));
    }

    public function testItSkipsWhatIsNotAPhpFileOfTheFolder(): void
    {
        $this->folder->write('migrations/0-first.txt', '');
        $this->folder->write('migrations/README.md', '');
        $this->folder->write('migrations/.gitkeep', '');
        $this->folder->write('migrations/.20261216143000_hidden.php');
        $this->folder->write('migrations/old/20261216143000_deeper.php');
        $this->folder->mkdir('migrations/20261216143000_folder.php');
        $this->folder->write('migrations/20261216143000_a.php');

        $this->assertSame([[null, 'a']], $this->found('migrations'));
    }

    public function testAFolderWithNoMigrationIsNotAnError(): void
    {
        $this->folder->mkdir('migrations');
        $this->folder->mkdir('modules');

        $this->assertSame([], $this->found('migrations', 'modules/*/migrations'));
        $this->assertSame([], $this->found());
    }

    public function testItTakesAnAbsoluteFolderAndBackslashes(): void
    {
        $this->folder->write('modules/blog/migrations/20261216143000_a.php');
        $folders = new Folders('/nowhere', $this->folder->path . '/modules/*/migrations', $this->folder->path . '\modules\blog');

        $this->assertSame('blog', $folders->migrations()[0]->module);
    }

    public function testSignsOfAPatternInTheRootAreOnlyPartOfItsName(): void
    {
        $folder = new TemporaryFolder('a [b] ');

        try {
            $folder->write('modules/blog/20261216143000_a.php');

            $this->assertCount(1, new Folders($folder->path, 'modules/*')->migrations());
            $this->assertCount(1, new Folders($folder->path, 'modules/blog')->migrations());
        } finally {
            $folder->remove();
        }
    }

    public function testItRefusesAFileWhoseNameIsNotAMigrations(): void
    {
        $path = $this->folder->write('migrations/helper.PHP');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("'{$path}' is not.");

        $this->found('migrations');
    }

    public function testItRefusesAVersionTwiceInOneModule(): void
    {
        $a = $this->folder->write('migrations/20261216143000_a.php');
        $b = $this->folder->write('migrations/20261216143000_b.php');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("Two migrations have the version 20261216143000: {$a} and {$b}.");

        $this->found('migrations');
    }

    public function testItRefusesAFileThatTwoPatternsFind(): void
    {
        $path = $this->folder->write('modules/blog/20261216143000_a.php');

        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("Two patterns of folders find {$path}.");

        $this->found('modules/*', 'modules/blog');
    }

    public function testItRefusesAFolderThatDoesNotExist(): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("There is no folder {$this->folder->path}/migration, or it cannot be read.");

        $this->found('migration');
    }

    public function testItRefusesAPatternWhoseModulesAreNowhere(): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("There is no folder {$this->folder->path}/module, or it cannot be read.");

        $this->found('module/*/migrations');
    }

    public function testItRefusesAPatternWithTwoStars(): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("A pattern of folders takes one *, which names the module; 'src/*/*' has more.");

        new Folders($this->folder->path, 'src/*/*');
    }

    /** @return list<array{?string, string}> the module and the name of each migration */
    private function found(string ...$patterns): array
    {
        return array_map(
            static fn (MigrationFile $file): array => [$file->module, $file->name],
            new Folders($this->folder->path, ...$patterns)->migrations()
        );
    }
}
