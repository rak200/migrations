<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use DateTimeImmutable;

/**
 * An attempt to apply a migration, or to undo it, as the {@see History} holds it.
 *
 * The last one of a migration is its state.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Attempt
{
    /**
     * The flag of one that a person recorded with `resolve`. Nothing ran in it.
     *
     * @internal
     */
    public const string RESOLVED = 'resolve';

    /**
     * The flag of one that a person recorded with `baseline`, for a database that is older than it. Nothing
     * ran in it.
     *
     * @internal
     */
    public const string BASELINED = 'baseline';

    /**
     * The flag of one that stopped in a transaction. What ran of it was rolled back, but for the rows that it
     * wrote to a table with no transactions.
     *
     * @internal
     */
    public const string ROLLED_BACK = 'in a transaction';

    /** Takes what a row of the history holds. */
    public function __construct(
        /** Its number in the history. A later attempt has a higher one. */
        public int $id,
        /** The module of the migration, or null in a project with one folder. */
        public ?string $module,
        /** The version of the migration, which with its module says which one it is. */
        public Version $version,
        /** The name of the migration, for people. */
        public string $name,
        /** Whether it applies the migration or undoes it. */
        public Direction $direction,
        /** How it ended, or that it has not. */
        public State $state,
        /** The run it was part of. All that one `migrate` applied has the same number. */
        public int $batch,
        /**
         * What applies the migration and what undoes it, as they were when it was applied, in an attempt to
         * undo it too. It tells whether the file changed since.
         */
        public RecordedMigration $recorded,
        /** How many statements it has: the ones that apply the migration, or the ones that undo it. */
        public int $total,
        /** How many of them are known to have run. */
        public int $done,
        /** The code of the error that ended it: MariaDB's number, or PostgreSQL's SQLSTATE. */
        public ?string $errorCode,
        /** When it began, in UTC, by the clock of the server. */
        public DateTimeImmutable $startedAt,
        /** When it ended, or null when it has not. */
        public ?DateTimeImmutable $finishedAt,
        /**
         * What else there is to know of it: what the run was given that changes what it may do, such as
         * `NoDrop off`, `in a transaction` for one that stopped in one, and `resolve` or `baseline` for one
         * that a person recorded.
         *
         * @var list<string>
         */
        public array $flags = []
    ) {}

    /** Whether the database has the migration: it was applied, and not undone since. */
    public function isApplied(): bool
    {
        return $this->state === match ($this->direction) {
            Direction::Up => State::Done,
            // It left nothing, so it undid nothing.
            Direction::Down => State::Failed,
        };
    }

    /**
     * Whether it began, and nothing says that all of it ran, or none: a run is at it, or it stopped halfway.
     */
    public function isHalfway(): bool
    {
        return $this->state === State::Running || $this->state === State::Stopped;
    }
}
