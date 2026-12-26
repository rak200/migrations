<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Version;

use function date_default_timezone_get;
use function date_default_timezone_set;
use function gmdate;

/**
 * @internal
 */
#[CoversClass(Version::class)]
final class VersionTest extends TestCase
{
    public function testItKeepsTheFourteenDigits(): void
    {
        $version = new Version('20261216143000');

        $this->assertSame('20261216143000', $version->value);
        $this->assertSame('20261216143000', (string) $version);
    }

    public function testItReadsTheTimeInUtcWhateverTheTimeZoneOfTheMachine(): void
    {
        $zone = date_default_timezone_get();

        // Summer time began there at midnight, so 00:30 did not exist on that day.
        date_default_timezone_set('America/Sao_Paulo');

        try {
            $this->assertSame('20181104003000', new Version('20181104003000')->value);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    #[DataProvider('past')]
    public function testTheNextOneIsNowInUtc(?Version $after): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Sao_Paulo');

        try {
            $start = gmdate('YmdHis');
            $next = Version::next($after)->value;

            $this->assertGreaterThanOrEqual($start, $next);
            $this->assertLessThanOrEqual(gmdate('YmdHis'), $next);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** @return iterable<string, array{?Version}> */
    public static function past(): iterable
    {
        yield 'after none' => [null];

        yield 'after an old one' => [new Version('20200101000000')];
    }

    public function testTheNextOneComesAfterOneWhoseTimeHasNotCome(): void
    {
        $now = new Version(gmdate('YmdHis'));

        $this->assertGreaterThan($now->value, Version::next($now)->value);
        $this->assertSame('21000101000000', Version::next(new Version('20991231235959'))->value);
    }

    #[DataProvider('invalid')]
    public function testItRefusesWhatIsNotATime(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("such as 20261216143000; '{$value}' is not.");

        new Version($value);
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];

        yield 'too short' => ['202612161430'];

        yield 'too long' => ['202612161430001'];

        yield 'letters' => ['2026121614300x'];

        yield 'a day that does not exist' => ['20260230120000'];

        yield 'an hour that does not exist' => ['20261216250000'];

        yield 'a line break at the end' => ["20261216143000\n"];
    }
}
