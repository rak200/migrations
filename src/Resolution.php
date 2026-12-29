<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * What a {@see Resolver} is about to record of a migration: that a database has it, or that it does not.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Resolution
{
    /** Takes what was found of the migration, and what a person says of it. */
    public function __construct(
        /** Its file, or its last attempt when it has no file here. */
        public Attempt|MigrationFile $migration,
        /** Its last attempt on the database, or null when there was none. */
        public ?Attempt $attempt,
        /** Whether the database has it, as the person says. */
        public bool $isApplied,
        /**
         * The SQL that the history then has of it, and what undoes it. For one that is applied, that is what
         * its file gives now, and with no file what was recorded before. For one that is not, it is the other
         * way round.
         */
        public RecordedMigration $recorded
    ) {}

    /**
     * Whether the history says already that the database has it, and only what undoes it is new.
     *
     * @phpstan-assert-if-true =Attempt $this->attempt
     */
    public function isOnlyReversal(): bool
    {
        return $this->isApplied && $this->attempt?->isApplied() === true;
    }
}
