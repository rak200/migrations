<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\LockTimeout;

/**
 * @internal
 */
#[CoversClass(LockTimeout::class)]
final class LockTimeoutTest extends TestCase
{
    #[TestWith(['1s', 1])]
    #[TestWith(['10s', 10])]
    #[TestWith(['99999s', 99999])]
    #[TestWith(['none', null])]
    public function testItIsInSecondsOrThereIsNone(string $limit, ?int $seconds): void
    {
        $this->assertSame($seconds, new LockTimeout($limit)->seconds);
    }

    #[DataProvider('others')]
    public function testItTakesNothingElse(string $limit): void
    {
        $this->expectExceptionObject(new InvalidArgumentException("How long a statement waits for a lock is written in seconds, such as 10s, or as none for no limit. '{$limit}' is neither."));

        new LockTimeout($limit);
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        yield 'nought, which is no limit on one server and no wait on the other' => ['0s'];

        yield 'a number alone' => ['10'];

        yield 'another unit' => ['10m'];

        yield 'a part of a second' => ['1.5s'];

        yield 'longer than a day' => ['100000s'];

        yield 'nothing' => [''];

        yield 'more before it' => ['a10s'];

        yield 'more after it' => ["10s\n"];
    }
}
