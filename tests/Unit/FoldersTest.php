<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Folders;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;
use function file_get_contents;
use function gmdate;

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

    public function testItWritesANewMigrationAndTheFolderItGoesIn(): void
    {
        $start = gmdate('YmdHis');
        $file = new Folders($this->folder->path, 'database/migrations')->create('add_plan_to_users');

        $this->assertSame("{$this->folder->path}/database/migrations/{$file->version}_add_plan_to_users.php", $file->path);
        $this->assertGreaterThanOrEqual($start, $file->version->value);
        $this->assertNull($file->module);
        $this->assertSame(<<<'PHP'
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

            PHP, file_get_contents($file->path));
    }

    public function testANewMigrationCannotRunBeforeItsStepsAreWritten(): void
    {
        $file = new Folders($this->folder->path, 'migrations')->create('a');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This migration has no steps yet.');

        $file->load()->up(new PostgresDialect('18'));
    }

    #[DataProvider('names')]
    public function testANameCanBeTypedInOtherWays(string $name): void
    {
        $this->assertSame('add_plan_to_users', new Folders($this->folder->path, 'migrations')->create($name)->name);
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'as a class' => ['AddPlanToUsers'];

        yield 'with hyphens' => ['add-plan-to-users'];

        yield 'as a sentence' => ['Add plan to users'];
    }

    #[DataProvider('wrongNames')]
    public function testItRefusesANameThatAFileCannotHave(string $name): void
    {
        try {
            new Folders($this->folder->path, 'migrations')->create($name);
            $this->fail('It was written.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame("The name of a migration has letters with no accent, digits and _, such as add_plan_to_users; '{$name}' is not one.", $error->getMessage());
            $this->assertDirectoryDoesNotExist("{$this->folder->path}/migrations");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function wrongNames(): iterable
    {
        yield 'none' => [''];

        yield 'with an accent' => ['preço'];

        yield 'of another folder' => ['../a'];

        yield 'with an extension' => ['a.php'];
    }

    public function testANewMigrationRunsAfterEveryOther(): void
    {
        $this->folder->write('modules/blog/migrations/20991231235959_a.php');
        $this->folder->write('modules/shop/migrations/20260101000000_b.php');

        $file = new Folders($this->folder->path, 'modules/*/migrations')->create('c', 'shop');

        $this->assertSame("{$this->folder->path}/modules/shop/migrations/21000101000000_c.php", $file->path);
        $this->assertSame('shop', $file->module);
    }

    public function testTheFirstMigrationOfAModuleCreatesItsFolder(): void
    {
        $this->folder->mkdir('migrations');
        $this->folder->mkdir('modules/blog');

        $file = new Folders($this->folder->path, 'migrations', 'modules/*/migrations')->create('a', 'blog');

        $this->assertSame("{$this->folder->path}/modules/blog/migrations/{$file->version}_a.php", $file->path);
    }

    public function testWithNoModuleItGoesToTheFirstFolderWithNoStar(): void
    {
        $this->folder->mkdir('modules/blog');
        $this->folder->mkdir('second');

        $file = new Folders($this->folder->path, 'modules/*', 'first', 'second')->create('a');

        $this->assertSame("{$this->folder->path}/first/{$file->version}_a.php", $file->path);
    }

    #[DataProvider('wrongModules')]
    public function testItRefusesAModuleThereIsNot(string $pattern, ?string $module, string $message): void
    {
        $this->folder->mkdir('modules/blog');
        $this->folder->mkdir('modules/shop/migrations');
        $this->folder->write('modules/README.md', 'a file, and not a module');
        $this->folder->mkdir('none');
        $this->folder->mkdir('other');

        try {
            new Folders($this->folder->path, $pattern)->create('a', $module);
            $this->fail('It was written.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame($message, $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function wrongModules(): iterable
    {
        yield 'not said' => ['modules/*/migrations', null, 'Say which module the migration is for. The project has: blog, shop.'];

        yield 'typed wrong' => ['modules/*/migrations', 'blgo', "There is no module 'blgo'. The project has: blog, shop."];

        yield 'a folder that is somewhere else' => ['modules/*/migrations', '../other', "There is no module '../other'. The project has: blog, shop."];

        yield 'a file' => ['modules/*', 'README.md', "There is no module 'README.md'. The project has: blog, shop."];

        yield 'where there is none' => ['none/*', 'blog', "There is no module 'blog'. The project has none."];

        yield 'where there are no modules' => ['migrations', 'blog', "There is no module 'blog'. The project has none."];
    }

    public function testItSaysEachModuleOnceAndNothingOfTheProjectsOwnFolder(): void
    {
        $this->folder->mkdir('a/blog');
        $this->folder->mkdir('b/blog');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs("There is no module 'c'. The project has: blog.");

        new Folders($this->folder->path, 'migrations', 'a/*', 'b/*')->create('a', 'c');
    }

    /** @return list<array{?string, string}> the module and the name of each migration */
    private function found(string $pattern, string ...$others): array
    {
        return array_map(
            static fn (MigrationFile $file): array => [$file->module, $file->name],
            new Folders($this->folder->path, $pattern, ...$others)->migrations()
        );
    }
}
