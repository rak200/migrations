<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * A migration that is going to be undone, with what a {@see Reverter} runs for that.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class PlannedReversal
{
    /** Takes the migration, and what was found for it. */
    public function __construct(
        /** Its last attempt on the database, which says which one it is. */
        public Attempt $attempt,
        /**
         * What undoes it, as it was recorded. Its `$inTransaction` is whether it runs in one on this server,
         * whose tables with no transactions count here.
         */
        public Reversal $reversal
    ) {}
}
