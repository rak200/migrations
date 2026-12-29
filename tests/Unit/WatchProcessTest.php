<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Tests\Fixtures\Processes;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\WatchProcess;

use function array_fill;
use function fclose;
use function file_get_contents;
use function fopen;
use function fwrite;
use function getcwd;
use function hrtime;
use function is_file;
use function posix_mkfifo;
use function stat;
use function unlink;
use function usleep;

/**
 * What goes between the two processes. That the connection of the first is not in the second is for the
 * database group to prove. On Windows no such process is started.
 *
 * @internal
 */
#[CoversClass(WatchProcess::class)]
#[RequiresOperatingSystemFamily('Linux')]
final class WatchProcessTest extends TestCase
{
    /** Writes what it reads, and at its end what its errors go to. */
    private const string READS = 'file_put_contents($argv[1], json_encode(fgets(STDIN))); $rest = stream_get_contents(STDIN); usleep(50_000); file_put_contents($argv[1], json_encode([$rest, fstat(STDERR)["rdev"]]), FILE_APPEND);';

    /** Goes on whatever its input says. */
    private const string HANGS = 'file_put_contents($argv[1], getmypid()); sleep(30);';

    private TemporaryFolder $folder;

    /** Where the process of a test writes. */
    private string $file;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
        $this->file = "{$this->folder->path}/said";
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testItIsToldOnceAndEndsWithItsInput(): void
    {
        $watch = $this->start(self::READS);
        $watch->begin();
        $watch->begin();
        $watch->end();

        // It was given the time to end by itself. Its errors go nowhere.
        $this->assertSame('"\n"["",' . (stat('/dev/null')['rdev'] ?? 'nothing') . ']', file_get_contents($this->file));
    }

    public function testOneThatWasNotToldIsEndedAtOnce(): void
    {
        $pauses = 0;
        $watch = $this->start(self::HANGS, static function () use (&$pauses): void {
            ++$pauses;
        });
        $this->waitForIt();
        $began = hrtime(true);

        $watch->end();

        $this->assertSame(0, $pauses);
        $this->assertLessThan(5e9, hrtime(true) - $began);
        $this->assertSame('', Processes::state($this->number()));
    }

    public function testOneThatHangsIsNotWaitedForForLong(): void
    {
        $pauses = [];
        $watch = $this->start(self::HANGS, static function (int $microseconds) use (&$pauses): void {
            $pauses[] = $microseconds;
        });
        $this->waitForIt();
        $watch->begin();

        $watch->end();

        $this->assertSame(array_fill(0, 100, 10_000), $pauses);
        $this->assertSame('', Processes::state($this->number()));
    }

    public function testOneThatIsGoneIsNoFailure(): void
    {
        $pauses = 0;
        $watch = $this->start('file_put_contents($argv[1], getmypid());', static function () use (&$pauses): void {
            ++$pauses;
        });
        $this->waitForIt();

        // Over, and left there for the one that started it.
        for ($i = 0; $i < 500 && Processes::state($this->number()) !== 'Z'; ++$i) {
            usleep(10_000);
        }

        $watch->begin();
        $watch->end();

        $this->assertSame(0, $pauses);
    }

    public function testItStartsInTheFolderThatItIsGiven(): void
    {
        foreach ([$this->folder->path, null] as $folder) {
            $watch = WatchProcess::start([PHP_BINARY, '-r', 'file_put_contents($argv[1], getcwd()); fgets(STDIN);', $this->file], $folder);
            $this->assertNotNull($watch);
            $this->waitForIt();
            $watch->end();

            $this->assertSame($folder ?? getcwd(), file_get_contents($this->file));
            unlink($this->file);
        }
    }

    public function testWhereItCannotStartThereIsNone(): void
    {
        $this->assertNull(WatchProcess::start(["{$this->folder->path}/nothing"]));
    }

    public function testNoRunBeginsWithoutALine(): void
    {
        $this->assertNull(WatchProcess::wait("{$this->folder->path}/nothing"));
        $this->assertNull(WatchProcess::wait($this->folder->write('empty', '')));
    }

    public function testThePauseEndsWithTheInput(): void
    {
        $path = "{$this->folder->path}/input";
        $this->assertTrue(posix_mkfifo($path, 0o600));
        // For both ways, as opening it for one alone waits for the other.
        $input = fopen($path, 'r+');
        $this->assertIsResource($input);
        fwrite($input, "\n");

        $pause = WatchProcess::wait($path);

        $this->assertNotNull($pause);
        $began = hrtime(true);
        $this->assertTrue($pause(100_000));
        $this->assertGreaterThan(0.09e9, hrtime(true) - $began);

        fclose($input);
        $began = hrtime(true);
        $this->assertFalse($pause(900_000));
        $this->assertLessThan(0.5e9, hrtime(true) - $began);
    }

    /** @param null|Closure(int): mixed $pause */
    private function start(string $code, ?Closure $pause = null): WatchProcess
    {
        return WatchProcess::start([PHP_BINARY, '-r', $code, $this->file], pause: $pause) ?? self::fail('It did not start.');
    }

    /** Waits for the process to write something. */
    private function waitForIt(): void
    {
        for ($i = 0; $i < 500 && (!is_file($this->file) || file_get_contents($this->file) === ''); ++$i) {
            usleep(10_000);
        }

        $this->assertFileExists($this->file);
    }

    /** The number of the process, which some of them write. */
    private function number(): int
    {
        return (int) file_get_contents($this->file);
    }
}
