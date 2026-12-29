<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * A migration that says how to undo it, in the place of what the builders of its steps would give.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface ReversibleMigration extends Migration
{
    /**
     * The steps that undo the change, in order. With none, there is nothing to undo.
     *
     * As {@see Migration::up()}, it returns the steps and runs none of them. They are rendered when the
     * migration is applied, and recorded with it. So an edit after that changes nothing on a database that
     * has it.
     *
     * @param Dialect $dialect the engine the steps are for, at its version
     *
     * @return iterable<RawSql|Statement>
     */
    public function down(Dialect $dialect): iterable;
}
