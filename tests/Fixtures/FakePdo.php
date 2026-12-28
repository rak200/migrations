<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Fixtures;

use Closure;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;

use function array_key_first;
use function array_shift;
use function count;
use function is_array;
use function is_int;
use function str_starts_with;

/**
 * A connection to no server: it keeps what is set and what is run, and answers what the test says.
 *
 * @phpstan-type Answer bool|int|list<array<string, mixed>>|PDOException|string
 */
final class FakePdo extends PDO
{
    /** @var array<int, mixed> */
    public array $attributes = [];

    /** @var list<array{string, list<null|int|string>}> each statement that ran, and its values */
    public array $ran = [];

    /** @var list<array{mixed, int}> each value that was bound before a statement ran, and its type */
    public array $bound = [];

    /** @var list<bool|PDOException> what comes after the first result of a statement: whether there is one more, or an error */
    public array $results = [];

    public function __construct(
        private readonly string $driver,
        private readonly string $version,
        /** @var array<string, Answer|Closure(): Answer> how a statement starts, and what it gives: a value, its rows, how many it changed, an error, or what a function says each time */
        private readonly array $answers = [],
        private bool $inTransaction = false
    ) {}

    /** An error as the driver gives it, with the SQLSTATE and the number of the server. */
    public static function error(string $state, int $number, string $message = 'It failed.'): PDOException
    {
        $error = new PDOException($message);
        $error->errorInfo = [$state, $number, $message];

        return $error;
    }

    /**
     * Gives one answer each time, and the last one from then on.
     *
     * @param Answer ...$answers
     *
     * @return Closure(): Answer
     */
    public static function series(array|bool|int|PDOException|string ...$answers): Closure
    {
        return static function () use (&$answers): array|bool|int|PDOException|string {
            $answer = $answers[array_key_first($answers)];

            if (count($answers) > 1) {
                array_shift($answers);
            }

            return $answer;
        };
    }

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

    public function beginTransaction(): bool
    {
        return $this->turn('BEGIN', true);
    }

    public function commit(): bool
    {
        return $this->turn('COMMIT', false);
    }

    public function rollBack(): bool
    {
        return $this->turn('ROLLBACK', false);
    }

    /**
     * Runs a statement, and gives its answer, or false, as with no row.
     *
     * @param list<null|int|string> $values
     *
     * @return bool|int|list<array<string, mixed>>|string
     */
    public function run(string $sql, array $values = []): array|bool|int|string
    {
        $this->ran[] = [$sql, $values];

        foreach ($this->answers as $start => $answer) {
            if (str_starts_with($sql, $start)) {
                $answer = $answer instanceof Closure ? $answer() : $answer;

                return $answer instanceof PDOException ? throw $answer : $answer;
            }
        }

        return false;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class($this, $query) extends PDOStatement {
            /** @var bool|int|list<array<string, mixed>>|string */
            private array|bool|int|string $answer = false;

            public function __construct(private readonly FakePdo $pdo, private readonly string $sql) {}

            public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
            {
                $this->pdo->bound[] = [$value, $type];

                return true;
            }

            /** @param null|list<null|int|string> $params */
            public function execute(?array $params = null): bool
            {
                $this->answer = $this->pdo->run($this->sql, $params ?? []);

                return true;
            }

            public function fetchColumn(int $column = 0): bool|int|string
            {
                return is_array($this->answer) ? throw new LogicException('The answer is rows.') : $this->answer;
            }

            /** @return list<array<string, mixed>> */
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return is_array($this->answer) && $mode === PDO::FETCH_ASSOC ? $this->answer : throw new LogicException('The answer is no rows, or was asked for in another way.');
            }

            public function nextRowset(): bool
            {
                if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
                    throw new LogicException('Only the driver of MariaDB has it.');
                }

                $result = array_shift($this->pdo->results) ?? false;

                return $result instanceof PDOException ? throw $result : $result;
            }

            public function rowCount(): int
            {
                return is_int($this->answer) ? $this->answer : throw new LogicException('The answer is no number.');
            }
        };
    }

    private function turn(string $sql, bool $inTransaction): bool
    {
        $this->run($sql);
        $this->inTransaction = $inTransaction;

        return true;
    }
}
