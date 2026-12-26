<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use LogicException;
use PDO;
use PDOException;
use PDOStatement;

use function is_array;
use function is_int;
use function str_starts_with;

/** A connection to no server: it keeps what is set and what is run, and answers what the test says. */
final class FakePdo extends PDO
{
    /** @var array<int, mixed> */
    public array $attributes = [];

    /** @var list<array{string, list<null|int|string>}> each statement that ran, and its values */
    public array $ran = [];

    public function __construct(
        private readonly string $driver,
        private readonly string $version,
        /** @var array<string, bool|int|list<array<string, mixed>>|PDOException|string> how a statement starts, and what it gives: a value, its rows, how many it changed, or an error */
        private readonly array $answers = [],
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

    /** @return bool|int|list<array<string, mixed>>|string what a statement gives, or false, as with no row */
    public function answer(string $sql): array|bool|int|string
    {
        foreach ($this->answers as $start => $answer) {
            if (str_starts_with($sql, $start)) {
                return $answer instanceof PDOException ? throw $answer : $answer;
            }
        }

        return false;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            public function __construct(private readonly FakePdo $pdo, private readonly string $sql) {}

            /** @param null|list<null|int|string> $params */
            public function execute(?array $params = null): bool
            {
                $this->pdo->ran[] = [$this->sql, $params ?? []];
                $this->pdo->answer($this->sql);

                return true;
            }

            public function fetchColumn(int $column = 0): bool|int|string
            {
                $answer = $this->pdo->answer($this->sql);

                return is_array($answer) ? throw new LogicException('The answer is rows.') : $answer;
            }

            /** @return list<array<string, mixed>> */
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                $answer = $this->pdo->answer($this->sql);

                return is_array($answer) && $mode === PDO::FETCH_ASSOC ? $answer : throw new LogicException('The answer is no rows, or was asked for in another way.');
            }

            public function rowCount(): int
            {
                $answer = $this->pdo->answer($this->sql);

                return is_int($answer) ? $answer : throw new LogicException('The answer is no number.');
            }
        };
    }
}
