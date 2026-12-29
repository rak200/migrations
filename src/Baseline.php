<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * What a {@see Resolver} is about to record of a database that is older than its migrations: which of them
 * it has.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Baseline
{
    /** Takes what a person says, and what there is to record of each migration. */
    public function __construct(
        /** The version of the last migration that the database has, or null when it has none. */
        public ?Version $to,
        /**
         * What there is to record, in the order of the versions: each migration that it has. When it has none,
         * that is said of each one, since a history with nothing in it says nothing.
         *
         * @var list<Resolution>
         */
        public array $resolutions,
        /**
         * The files of the ones that it does not have, which the next run applies.
         *
         * @var list<MigrationFile>
         */
        public array $pending
    ) {}
}
