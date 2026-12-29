<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\DataLoss;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\RawSql;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Enum\Privilege;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\Grant;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Revoke;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Delete;
use Rak200\SqlBuilder\Dml\Insert;
use Rak200\SqlBuilder\Dml\Select;
use Rak200\SqlBuilder\Dml\Update;

/**
 * What it says of each step. That a server does lose the values, or keeps them, is for the database group to
 * prove.
 *
 * @internal
 */
#[CoversClass(DataLoss::class)]
final class DataLossTest extends TestCase
{
    /**
     * @param null|bool $mariaDb    whether it can erase data there, or null where it cannot be written
     * @param null|bool $postgreSql the same
     */
    #[DataProvider('steps')]
    public function testWhatIsNotKnownToKeepTheDataCanEraseIt(RawSql|Statement $source, ?bool $mariaDb, ?bool $postgreSql, bool $isStrict = true): void
    {
        $said = static fn (?bool $expected, Target $target): ?bool => $expected === null ? null : DataLoss::isPossible(new PlannedStep($source, $target), $target, $isStrict);

        $this->assertSame([$mariaDb, $postgreSql], [
            $said($mariaDb, new Target(new MariaDbDialect('12.3'))),
            $said($postgreSql, new Target(new PostgresDialect('18'))),
        ]);
    }

    /** @return iterable<string, array{0: RawSql|Statement, 1: null|bool, 2: null|bool, 3?: bool}> */
    public static function steps(): iterable
    {
        $int = static fn (): Column => Column::create('a', DataType::Int);
        $change = static fn (Column $to, ?Column $from): Table => Table::alter('t')->modifyColumn($to, $from);

        yield 'a table made' => [Table::create('t')->column($int()), false, false];

        yield 'a table dropped' => [Table::drop('t'), true, true];

        yield 'a table emptied' => [Table::truncate('t'), true, true];

        yield 'what a table gets' => [Table::alter('t')->addColumn($int())->constraint(Check::create('c')->condition('a > 0'))->index(Index::create('i')->columns(['a'])), false, false];

        yield 'what holds no data' => [Table::alter('t')->dropConstraint('c')->dropIndex('i'), false, false];

        yield 'names and comments' => [Table::alter('t')->comment('b', 'a')->renameColumn('a', 'b')->renameTo('u'), false, false];

        yield 'a constraint checked' => [Table::alter('t')->validateConstraint('c'), null, false];

        yield 'a column dropped, after what erases nothing' => [Table::alter('t')->dropIndex('i')->dropColumn('a'), true, true];

        yield 'the character set of a table' => [Table::alter('t')->charset('utf8mb4'), true, null];

        yield 'a column of a size, a default and a comment' => [
            $change(Column::create('a', DataType::VarChar)->length(20)->default('x')->comment('y'), Column::create('a', DataType::VarChar)->length(20)), false, false,
        ];

        yield 'a narrower column' => [$change(Column::create('a', DataType::VarChar)->length(20), Column::create('a', DataType::VarChar)->length(30)), true, true];

        yield 'a wider column, which is another type too' => [$change(Column::create('a', DataType::BigInt), $int()), true, true];

        yield 'text in another character set' => [$change(Column::create('a', DataType::Text)->charset('latin1'), Column::create('a', DataType::Text)->charset('utf8mb4')), true, null];

        yield 'numbers with no sign' => [$change($int()->unsigned(), $int()), true, null];

        yield 'one type by two names' => [$change(Column::create('a', DataType::TimestampTz), Column::create('a', DataType::Timestamp)), false, true];

        yield 'a column that was anything' => [$change($int(), null), true, true];

        yield 'a column that was nothing that MariaDB has' => [$change(Column::create('a', DataType::Enum)->values(['a']), Column::create('a', DataType::Enum)), true, null];

        yield 'a column that takes NULL now' => [$change(Column::create('a', DataType::Timestamp), Column::create('a', DataType::Timestamp)->nullable(false)), false, false];

        yield 'a column that never took it' => [$change(Column::create('a', DataType::Timestamp)->nullable(false)->comment('x'), Column::create('a', DataType::Timestamp)->nullable(false)), false, false];

        yield 'a column that takes no NULL any more, where the server refuses one' => [$change($int()->nullable(false), $int()), false, false];

        yield 'the same, where it writes a 0' => [$change($int()->nullable(false), $int()), true, false, false];

        yield 'a time that takes no NULL any more, where the server writes that of now' => [$change(Column::create('a', DataType::Timestamp)->nullable(false), Column::create('a', DataType::Timestamp)), true, false];

        yield 'a time with its zone, which is the same there' => [$change(Column::create('a', DataType::TimestampTz)->nullable(false), Column::create('a', DataType::TimestampTz)), true, false];

        yield 'a column that numbers its rows now' => [$change($int()->autoIncrement(), $int()), true, null];

        yield 'a column that did already' => [$change($int()->autoIncrement()->comment('x'), $int()->autoIncrement()), false, null];

        yield 'a column that does no more' => [$change($int(), $int()->autoIncrement()), false, null];

        yield 'a column that the server fills now' => [$change($int()->generatedAs(Expr::raw('b + 1')), $int()), true, null];

        yield 'a column that it filled' => [$change($int(), $int()->generatedAs(Expr::raw('b + 1'))), true, null];

        yield 'a column that it fills in another way' => [$change($int()->generatedAs(Expr::raw('b + 2'), true), $int()->generatedAs(Expr::raw('b + 1'), true)), false, false];

        yield 'an index made' => [Index::create('i')->table('t')->columns(['a']), false, false];

        yield 'an index dropped' => [Index::drop('i')->table('t'), false, false];

        yield 'an index dropped, with the keys that need it' => [Index::drop('i')->cascade(), null, false];

        yield 'a view made' => [View::create('v')->query(Select::create()->from('t')), false, false];

        yield 'a view dropped' => [View::drop('v'), false, false];

        yield 'a view dropped, with the columns of its type' => [View::drop('v')->cascade(), true, true];

        yield 'a type made' => [EnumType::create('e')->values(['a']), null, false];

        yield 'a type dropped' => [EnumType::drop('e'), null, false];

        yield 'a type dropped, with the columns that have it' => [EnumType::drop('e')->cascade(), null, true];

        yield 'a schema made' => [Schema::create('s'), null, false];

        yield 'a schema dropped' => [Schema::drop('s'), null, false];

        yield 'a schema dropped, with its tables' => [Schema::drop('s')->cascade(), null, true];

        yield 'a sequence made' => [Sequence::create('q'), false, false];

        yield 'a sequence that starts again' => [Sequence::alter('q')->restart(1), true, true];

        yield 'a sequence dropped' => [Sequence::drop('q'), true, true];

        yield 'a privilege given' => [Grant::create(Privilege::Select)->on('t')->to('u'), false, false];

        yield 'a privilege taken' => [Revoke::create(Privilege::Select)->on('t')->from('u'), false, false];

        yield 'rows written' => [Insert::create()->into('t')->columns('a')->values(1), true, true];

        yield 'rows changed' => [Update::create()->table('t')->set('a', 1), true, true];

        yield 'rows deleted' => [Delete::create()->from('t'), true, true];

        yield 'rows read, by what can be a function' => [Select::create()->select(Expr::raw('f()')), true, true];

        yield 'raw SQL, with nothing to run on one of them' => [new RawSql(mariadb: 'SELECT 1', pgsql: []), true, false];
    }
}
