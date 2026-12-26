<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use ArrayObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\PhpFile;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Throwable;

use function symlink;

/**
 * @internal
 */
#[CoversClass(PhpFile::class)]
final class PhpFileTest extends TestCase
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

    public function testItIncludesTheFileOnEachCall(): void
    {
        $path = $this->folder->write('a.php', '<?php return new ArrayObject();');

        $this->assertNotSame($this->load($path), $this->load($path));
    }

    public function testTheFileSeesNoVariableButItsPath(): void
    {
        $path = $this->folder->write('a.php', '<?php return new ArrayObject(isset($this) ? ["this"] : array_keys(get_defined_vars()));');

        $this->assertSame(['path'], $this->load($path)->getArrayCopy());
    }

    public function testItRefusesAFileThatIsNotThere(): void
    {
        $this->expectExceptionObject(new InvalidPolicyException("There is no file {$this->folder->path}/a.php."));

        $this->load("{$this->folder->path}/a.php");
    }

    #[DataProvider('contents')]
    public function testItRefusesAFileThatReturnsAnythingElse(string $content, string $returned): void
    {
        $path = $this->folder->write('a.php', $content);

        $this->expectExceptionObject(new InvalidPolicyException("{$path} has to return a ArrayObject, and returned {$returned}."));

        $this->load($path);
    }

    /** @return iterable<string, array{string, string}> */
    public static function contents(): iterable
    {
        yield 'nothing, which gives 1' => ['<?php', 'int'];

        yield 'another object' => ['<?php return new stdClass();', 'stdClass'];

        yield 'a name' => ['<?php return ArrayObject::class;', 'string'];
    }

    #[DataProvider('errors')]
    public function testItNamesTheLineOfTheFileThatLedToAnError(string $content, int $line, string $message): void
    {
        $this->folder->write('other.php', "<?php\n\n\n\n\nthrow new LogicException('Elsewhere.');");
        $path = $this->folder->write('a.php', $content);

        try {
            $this->load($path);
            $this->fail('It was loaded.');
        } catch (InvalidPolicyException $error) {
            $this->assertInstanceOf(Throwable::class, $error->getPrevious());
            $this->assertSame("{$path}, line {$line}: {$message}", $error->getMessage());
        }
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function errors(): iterable
    {
        yield 'in how it is written' => ["<?php\n\nreturn new class {", 3, 'Unclosed \'{\''];

        yield 'thrown in it' => ["<?php\n\n\nthrow new LogicException('Here.');", 4, 'Here.'];

        yield 'thrown far into what it calls' => [
            "<?php\n\n\n\nreturn Rak200\\Migrations\\Policy::create()\n    ->folders('*/b/*');",
            6,
            "A pattern of folders takes one *, which names the module; '*/b/*' has more.",
        ];

        yield 'thrown in another file' => ["<?php\n\nrequire __DIR__ . '/other.php';", 3, 'Elsewhere.'];

        yield 'thrown in a function of its own' => ["<?php\n\n\$f = static function () {\n    require __DIR__ . '/other.php';\n};\n\n\$f();", 4, 'Elsewhere.'];
    }

    public function testItNamesTheLineThroughALinkToo(): void
    {
        $path = $this->folder->write('a.php', "<?php\n\nrequire __DIR__ . '/other.php';");
        $this->folder->write('other.php', "<?php throw new LogicException('Elsewhere.');");
        symlink($path, "{$this->folder->path}/link.php");

        $this->expectExceptionObject(new InvalidPolicyException("{$this->folder->path}/link.php, line 3: Elsewhere."));

        $this->load("{$this->folder->path}/link.php");
    }

    /** @return ArrayObject<array-key, mixed> */
    private function load(string $path): ArrayObject
    {
        return PhpFile::load($path, ArrayObject::class, InvalidPolicyException::class);
    }
}
