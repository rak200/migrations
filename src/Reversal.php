<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;

/**
 * What undoes a migration on a server, or why nothing does.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Reversal
{
    /** Takes what was rendered of it, or recorded. */
    public function __construct(
        /**
         * Its steps in the order they run, each with its statements. With none, there is nothing to undo.
         *
         * @var list<list<PreparedStatement>>
         */
        public array $steps = [],
        /**
         * Whether it can run in a transaction, so that a failure undoes nothing of the migration. On MariaDB, a
         * table that has none can still be in it.
         */
        public bool $inTransaction = false,
        /**
         * Whether it can erase data, as when it drops a table or a column, or gives a column the type of before.
         * Raw SQL counts, and so does a builder that reads or writes rows.
         */
        public bool $erases = false,
        /** Why nothing undoes the migration, or null when this does. */
        public ?string $reason = null
    ) {}

    /**
     * Every statement, in the order they run.
     *
     * @return list<PreparedStatement>
     */
    public function statements(): array
    {
        return Arr::flatMap($this->steps, static fn (array $statements): array => $statements);
    }
}
