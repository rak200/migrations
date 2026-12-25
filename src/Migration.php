<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Dialect\Dialect;

/**
 * One change to a database, written with the builders of rak200/sql-builder, and in SQL where they
 * do not reach.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
interface Migration
{
    /**
     * The steps of the change, in order.
     *
     * It returns the steps and runs none of them, so it receives no connection. It has to give the
     * same steps every time, since a migration is rendered again long after it was applied: no
     * date of today and no random value.
     *
     * @param Dialect $dialect the engine the steps are for, at its version
     *
     * @return iterable<RawSql|Statement>
     */
    public function up(Dialect $dialect): iterable;
}
