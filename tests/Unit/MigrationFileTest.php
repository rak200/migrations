<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use ParseError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;

use function hash;

/**
 * @internal
 */
#[CoversClass(MigrationFile::class)]
final class MigrationFileTest extends TestCase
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

    public function testItReadsWhoTheMigrationIsFromTheNameOfTheFile(): void
    {
        $file = new MigrationFile('blog/20261216143000_add_2_plans.php', 'blog');

        $this->assertSame('blog/20261216143000_add_2_plans.php', $file->path);
        $this->assertSame('blog', $file->module);
        $this->assertSame('20261216143000', $file->version->value);
        $this->assertSame('add_2_plans', $file->name);
        $this->assertNull(new MigrationFile('20261216143000_a.php')->module);
    }

    #[DataProvider('names')]
    public function testItRefusesANameThatIsNotAMigrations(string $name): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("with the name in lower case; 'blog/{$name}' is not.");

        new MigrationFile("blog/{$name}");
    }

    /** @return iterable<string, array{string}> */
    public static function names(): iterable
    {
        yield 'no version' => ['add_plan.php'];

        yield 'no name' => ['20261216143000.php'];

        yield 'an empty name' => ['20261216143000_.php'];

        yield 'upper case' => ['20261216143000_AddPlan.php'];

        yield 'a hyphen' => ['20261216143000_add-plan.php'];

        yield 'something before the version' => ['v20261216143000_add_plan.php'];

        yield 'another extension' => ['20261216143000_add_plan.php.bak'];

        yield 'an extension in upper case' => ['20261216143000_add_plan.PHP'];

        yield 'a line break at the end' => ["20261216143000_add_plan.php\n"];
    }

    public function testItNamesTheFileWhoseVersionIsNotATime(): void
    {
        $this->expectException(InvalidMigrationException::class);
        $this->expectExceptionMessage("blog/20261316143000_a.php: A version is a UTC time in 14 digits, such as 20261216143000; '20261316143000' is not.");

        new MigrationFile('blog/20261316143000_a.php');
    }

    public function testItLoadsTheMigrationAsManyTimesAsAsked(): void
    {
        $file = new MigrationFile($this->folder->write('20261216143000_a.php'));

        $this->assertNotSame($file->load(), $file->load());
    }

    public function testItRefusesAFileThatReturnsSomethingElse(): void
    {
        $path = $this->folder->write('20261216143000_a.php', '<?php');

        $this->expectExceptionObject(new InvalidMigrationException("{$path} has to return a Rak200\\Migrations\\Migration, and returned int."));

        new MigrationFile($path)->load();
    }

    public function testItNamesTheFileThatCannotBeIncluded(): void
    {
        $path = $this->folder->write('20261216143000_a.php', "<?php\n\nreturn new class {");

        try {
            new MigrationFile($path)->load();
            $this->fail('It was loaded.');
        } catch (InvalidMigrationException $error) {
            $this->assertInstanceOf(ParseError::class, $error->getPrevious());
            $this->assertSame("{$path}, line 3: {$error->getPrevious()->getMessage()}", $error->getMessage());
        }
    }

    #[DataProvider('lineEndings')]
    public function testItsChecksumIsOfWhatItHoldsWhateverTheLineEndings(string $content, string $same): void
    {
        $file = new MigrationFile($this->folder->write('20261216143000_a.php', $content));

        $this->assertSame(hash('sha256', $same), $file->checksum());
    }

    /** @return iterable<string, array{string, string}> */
    public static function lineEndings(): iterable
    {
        yield 'Unix' => ["<?php\nreturn 1;\n", "<?php\nreturn 1;\n"];

        yield 'Windows' => ["<?php\r\nreturn 1;\r\n", "<?php\nreturn 1;\n"];
    }
}
