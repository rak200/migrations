<?php

declare(strict_types=1);

namespace Rak200\Migrations;

/**
 * A migration that runs outside a transaction, for what the server refuses inside one, such as `VACUUM`
 * on PostgreSQL.
 *
 * When a statement of it fails, the ones before it stay, and no migration runs until someone settles
 * it with `resolve`. So it is best with one statement alone.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface NonTransactionalMigration extends Migration {}
