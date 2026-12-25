<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;

/**
 * What is recorded of a migration when it runs: its SQL, and what tells later whether it changed.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RecordedMigration
{
    /** Takes what was recorded, as it was. */
    public function __construct(
        /** The server it was rendered for, at the version of then. */
        public Target $target,
        /** The SHA-256 of its statements and of the values they bind. Line endings do not count. */
        public string $checksum,
        /** The SHA-256 of its file. Line endings do not count. */
        public string $fileChecksum,
        /** Its steps, as JSON. */
        public string $sql
    ) {}

    /** What there is to record of a migration that is going to run. */
    public static function fromPlan(PlannedMigration $migration): self
    {
        $steps = Arr::map($migration->steps, static fn (PlannedStep $step): array => $step->statements);

        return new self(
            $migration->target,
            RecordedSql::checksum($steps),
            $migration->fileChecksum,
            RecordedSql::encode($steps)
        );
    }

    /**
     * Every statement that was recorded, in the order they run.
     *
     * @return list<PreparedStatement>
     *
     * @throws InvalidRecordException when a newer release recorded them, or the text is not whole
     */
    public function statements(): array
    {
        return Arr::flatMap(RecordedSql::decode($this->sql, $this->target), static fn (array $statements): array => $statements);
    }

    /**
     * Renders the file again, for the same server, and gives what changed since it ran, or null when
     * the SQL is the same. An edit that gives the same SQL is no difference.
     *
     * @throws InvalidRecordException when what was recorded cannot be read
     */
    public function compare(MigrationFile $file): ?Difference
    {
        $edited = $file->checksum() !== $this->fileChecksum;

        try {
            $now = self::fromPlan(new PlannedMigration($file, $this->target));
        } catch (InvalidMigrationException $error) {
            return new Difference($file, $edited, $this->statements(), [], $error);
        }

        return $now->checksum === $this->checksum
            ? null
            : new Difference($file, $edited, $this->statements(), $now->statements());
    }
}
