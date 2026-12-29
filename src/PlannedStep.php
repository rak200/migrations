<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\SqlBuilder\Common\PreparableStatement;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\IrreversibleException;
use Rak200\SqlBuilder\Ddl\Reversible;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Iter;
use Rak200\Utils\Regex;
use Throwable;

use function get_debug_type;

/**
 * A step of a migration, rendered for a target.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class PlannedStep
{
    /** What opens or ends a transaction on MariaDB. `BEGIN NOT ATOMIC` starts a block, and ends none. */
    private const string MARIADB_TRANSACTION = '~^ ?(?:BEGIN(?! NOT\b)|START TRANSACTION|COMMIT|ROLLBACK(?! (?:WORK )?TO\b)|XA|SET .*(?<![\w@])(?:@@(?:\w+\.)?)?autocommit)\b~i';

    /** The same on PostgreSQL, where `END` and `ABORT` are other names for `COMMIT` and `ROLLBACK`. */
    private const string POSTGRESQL_TRANSACTION = '~^ ?(?:BEGIN|START TRANSACTION|COMMIT|END|ROLLBACK(?! (?:(?:WORK|TRANSACTION) )?TO\b)|ABORT|PREPARE TRANSACTION)\b~i';

    /** The step, as the migration gave it. */
    public RawSql|Statement $source;

    /**
     * What the step runs, in order. A builder of a table can take several statements on PostgreSQL,
     * and raw SQL can have any number of them, or none.
     *
     * Each is the SQL that `PDO::prepare()` takes, and the values to bind to it.
     *
     * @var list<PreparedStatement>
     */
    public array $statements;

    /**
     * Renders the step.
     *
     * @throws InvalidMigrationException when it is not a step, or cannot run as it is. What the
     *                                   builder itself refuses, it throws as its own.
     */
    public function __construct(mixed $source, Target $target)
    {
        if (!$source instanceof RawSql && !$source instanceof Statement) {
            throw new InvalidMigrationException(
                'A step is a builder of a statement, or a RawSql, and this is ' . get_debug_type($source) . '.'
            );
        }

        $this->source = $source;
        $this->statements = match (true) {
            $source instanceof RawSql => self::raw($source, $target),
            $source instanceof PreparableStatement => [self::bound($source, $target)],
            default => self::defined($source, $target),
        };

        foreach ($this->statements as $statement) {
            $placeholders = Arr::count(new PdoText($statement->sql, $target->engine)->placeholders);
            $values = Arr::count($statement->parameters);

            if ($placeholders !== $values) {
                throw new InvalidMigrationException(
                    "Its placeholders and its values do not match, {$placeholders} to {$values}: outside quotes, PDO takes each ? and each :name for a placeholder. PostgreSQL's ? operator is written ??."
                );
            }
        }
    }

    /**
     * The step that undoes this one, as its builder gives it.
     *
     * @internal
     *
     * @throws IrreversibleException when the builder does not hold what that takes, or it could undo more
     *                               than this one did
     * @throws Throwable             what the builder throws for what the server cannot do
     */
    public function reverse(Target $target): self
    {
        if ($this->statements === []) {
            return $this;
        }

        if (!$this->source instanceof Reversible) {
            throw new IrreversibleException(($this->source instanceof RawSql ? 'Raw SQL' : 'A builder that reads or writes rows') . ' does not say what undoes it.');
        }

        if ($this->source instanceof Grant) {
            throw new IrreversibleException('GRANT does not hold which of its privileges the users had already, and a REVOKE would take those too.');
        }

        $reverse = new self($this->source->reverse(), $target);

        // The builder gives this for what was made with IF NOT EXISTS.
        if (Iter::any($reverse->statements, static fn (PreparedStatement $statement): bool => Regex::matches('~\bIF EXISTS\b~', DropGuard::outline($statement->sql, $target->engine)))) {
            throw new IrreversibleException('With IF NOT EXISTS, what is there can be older than the migration, and it would be dropped too.');
        }

        return $reverse;
    }

    /** @return list<PreparedStatement> */
    private static function raw(RawSql $source, Target $target): array
    {
        return Arr::map($source->statements($target->engine), static function (string $sql) use ($target): PreparedStatement {
            $text = DropGuard::outline($sql, $target->engine);

            if (Regex::matches($target->engine === Engine::MariaDB ? self::MARIADB_TRANSACTION : self::POSTGRESQL_TRANSACTION, $text)) {
                throw new InvalidMigrationException('It opens or ends a transaction, and the run does that itself, with its history. Leave it out.');
            }

            if ($target->engine === Engine::MariaDB && Regex::matches('~^ ?LOCK TABLES?\b~i', $text)) {
                throw new InvalidMigrationException('With LOCK TABLES, MariaDB lets a session use no other table than the ones it locks, and the run writes to its history. Leave it out.');
            }

            return self::statement(new PdoText($sql, $target->engine), $target);
        });
    }

    /** A builder that binds its values: the ones that read and write rows. */
    private static function bound(PreparableStatement $source, Target $target): PreparedStatement
    {
        $statement = $source->prepare($target->dialect);

        foreach ($statement->positions as $key => [$position]) {
            if ($statement->parameters[$position] === null) {
                throw new InvalidMigrationException(
                    "Expr::param('{$key}') has no value, and nothing gives it one later: it would be NULL. Write the value, or null itself."
                );
            }
        }

        return $statement;
    }

    /**
     * A builder that writes its values into the SQL: the ones that define tables and all else.
     *
     * @return list<PreparedStatement>
     */
    private static function defined(Statement $source, Target $target): array
    {
        return Arr::map($source->toStatements($target->dialect), static function (string $sql) use ($target): PreparedStatement {
            if ($target->engine === Engine::PostgreSQL && Regex::matches('/^(?:CREATE(?: UNIQUE)?|DROP) INDEX CONCURRENTLY /', $sql)) {
                throw new InvalidMigrationException(
                    'concurrently() is not supported on PostgreSQL yet: when it fails, an invalid index stays behind. Without it, writes to the table wait for the index.'
                );
            }

            return self::statement(PdoText::fromBuilder($sql, $target->engine), $target);
        });
    }

    private static function statement(PdoText $text, Target $target): PreparedStatement
    {
        return new PreparedStatement($text->sql, dialect: $target->dialect, escapes: $text->escapes);
    }
}
