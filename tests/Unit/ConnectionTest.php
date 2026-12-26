<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Exception\InvalidPolicyException;

/**
 * @internal
 */
#[CoversClass(Connection::class)]
final class ConnectionTest extends TestCase
{
    public function testItHoldsWhatTheProjectKnows(): void
    {
        $pdo = self::createStub(PDO::class);
        $connection = new Connection($pdo, 'production', 'db1/app');

        $this->assertSame([$pdo, 'production', ['db1/app']], [$connection->pdo, $connection->environment, $connection->databases]);
    }

    public function testADatabaseCanHaveMoreThanOneName(): void
    {
        $this->assertSame(['db1/app', 'db1/test'], new Connection(self::createStub(PDO::class), 'ci', ["db1/app\n", '', false, null, ' db1/test'])->databases);
    }

    #[DataProvider('nothing')]
    public function testItRefusesToHaveNoEnvironment(false|string|null $environment): void
    {
        $this->expectExceptionObject(new InvalidPolicyException('A connection has to say its environment, such as production or ci, and this one does not.'));

        new Connection(self::createStub(PDO::class), $environment, 'db1/app');
    }

    #[DataProvider('nothing')]
    public function testADatabaseCanHaveNoName(false|string|null $database): void
    {
        $this->assertSame([], new Connection(self::createStub(PDO::class), 'ci', $database)->databases);
        $this->assertSame([], new Connection(self::createStub(PDO::class), 'ci')->databases);
    }

    /** @return iterable<string, array{null|false|string}> */
    public static function nothing(): iterable
    {
        yield 'null' => [null];

        yield 'what getenv() gives' => [false];

        yield 'an empty string' => [''];

        yield 'spaces' => ['  '];
    }
}
