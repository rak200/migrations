<?php

declare(strict_types=1);

use Rak200\Migrations\Migration;
use Rak200\Migrations\RawSql;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Dml\Insert;

return new class implements Migration {
    public function up(Dialect $dialect): iterable
    {
        // One statement on MariaDB, and two on PostgreSQL, where an index is a statement of its own.
        yield Table::create('migrations_plan')
            ->column(Column::create('id', DataType::Int)->primaryKey())
            ->column(Column::create('note', DataType::VarChar)->length(80)->default("Is it 'on'? ?? :x \\"))
            ->index(Index::create('migrations_plan_note')->columns(['note']))
        ;

        yield new RawSql(
            mariadb: "CREATE TRIGGER migrations_plan_mark BEFORE INSERT ON migrations_plan FOR EACH ROW SET NEW.note = CONCAT(NEW.note, '!')",
            pgsql: [
                "CREATE FUNCTION migrations_plan_mark() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN NEW.note := NEW.note || '!'; RETURN NEW; END $$",
                'CREATE TRIGGER migrations_plan_mark BEFORE INSERT ON migrations_plan FOR EACH ROW EXECUTE FUNCTION migrations_plan_mark()',
            ],
        );

        yield new RawSql(mariadb: [], pgsql: "COMMENT ON TABLE migrations_plan IS 'What is it?'");

        yield Insert::create()->into('migrations_plan')->columns('id', 'note')->values(1, "It's ? and ?? and :x");

        yield Insert::create()->into('migrations_plan')->columns('id')->values(2);
    }
};
