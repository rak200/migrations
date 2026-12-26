<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use PDO;
use PDOStatement;

/** A connection to no server: it keeps what is set and what is run, and gives one answer to all of it. */
final class FakePdo extends PDO
{
    /** @var array<int, mixed> */
    public array $attributes = [];

    /** @var list<array{string, array<mixed>}> each statement that ran, and its values */
    public array $ran = [];

    public function __construct(
        private readonly string $driver,
        private readonly string $version,
        public readonly ?string $answer = null,
        private readonly bool $inTransaction = false
    ) {}

    public function getAttribute(int $attribute): ?string
    {
        return match ($attribute) {
            PDO::ATTR_DRIVER_NAME => $this->driver,
            PDO::ATTR_SERVER_VERSION => $this->version,
            default => null,
        };
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->attributes[$attribute] = $value;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            public function __construct(private readonly FakePdo $pdo, private readonly string $sql) {}

            /** @param null|array<mixed> $params */
            public function execute(?array $params = null): bool
            {
                $this->pdo->ran[] = [$this->sql, $params ?? []];

                return true;
            }

            public function fetchColumn(int $column = 0): ?string
            {
                return $this->pdo->answer;
            }
        };
    }
}
