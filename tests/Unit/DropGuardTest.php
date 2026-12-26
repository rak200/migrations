<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\DropGuard;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\Statements;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Common\Statement;
use Rak200\SqlBuilder\Ddl\Check;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\EnumType;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Ddl\Schema;
use Rak200\SqlBuilder\Ddl\Sequence;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Ddl\View;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Dml\Delete;

use function str_repeat;

/**
 * That the servers do what the statements say is for the database group to prove, with the same ones.
 *
 * @internal
 */
#[CoversClass(DropGuard::class)]
final class DropGuardTest extends TestCase
{
    #[DataProviderExternal(Statements::class, 'refused')]
    #[DataProvider('refusedToo')]
    public function testItRefusesAndSaysWhatToWrite(Engine $engine, string $sql, string $instead): void
    {
        $this->assertStringContainsString($instead, (string) DropGuard::refusal($sql, $engine));
    }

    /** @return iterable<string, array{Engine, string, string}> what the database group cannot run, or loses nothing yet */
    public static function refusedToo(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield "{$engine->name}, a database" => [$engine, 'DROP DATABASE shop', 'Keep the schema'];
        }

        yield 'MariaDB, a backtick in a name' => [Engine::MariaDB, 'ALTER TABLE `or``ders` DROP note', 'Keep the column'];

        yield 'PostgreSQL, a quote in a name' => [Engine::PostgreSQL, 'ALTER TABLE "or""ders" DROP note', 'Keep the column'];

        yield 'MariaDB, a schema' => [Engine::MariaDB, 'DROP SCHEMA IF EXISTS shop', 'Keep the schema'];

        yield 'MariaDB, a database created again' => [Engine::MariaDB, 'CREATE OR REPLACE DATABASE shop', 'Write CREATE'];

        yield 'MariaDB, a schema created again' => [Engine::MariaDB, 'CREATE OR REPLACE SCHEMA shop', 'Write CREATE'];

        yield 'MariaDB, the table of a database' => [Engine::MariaDB, 'ALTER TABLE `shop` . orders DROP note', 'Keep the column'];

        yield 'MariaDB, a table named as a word of its syntax' => [Engine::MariaDB, 'ALTER TABLE logs RENAME period', 'Create the new one'];

        yield 'MariaDB, a table named as another' => [Engine::MariaDB, 'ALTER TABLE logs RENAME system', 'Create the new one'];

        yield 'MariaDB, the body of a routine' => [Engine::MariaDB, 'CREATE PROCEDURE clean() BEGIN DROP TABLE logs; END', 'Keep the table'];

        yield 'PostgreSQL, an extension' => [Engine::PostgreSQL, 'DROP EXTENSION citext CASCADE', 'Without CASCADE'];
    }

    #[DataProviderExternal(Statements::class, 'allowed')]
    #[DataProvider('allowedToo')]
    public function testItLetsTheOthersThrough(Engine $engine, string $sql): void
    {
        $this->assertNull(DropGuard::refusal($sql, $engine));
    }

    /** @return iterable<string, array{Engine, string}> what keeps the rows in another table, and what the rule does not see */
    public static function allowedToo(): iterable
    {
        yield 'MariaDB, a partition made a table' => [Engine::MariaDB, 'ALTER TABLE logs CONVERT PARTITION p0 TO TABLE old_logs'];

        yield 'PostgreSQL, a partition made a table' => [Engine::PostgreSQL, 'ALTER TABLE logs DETACH PARTITION old_logs'];

        yield 'MariaDB, built SQL' => [Engine::MariaDB, "EXECUTE IMMEDIATE 'DROP TABLE logs'"];

        yield 'PostgreSQL, built SQL' => [Engine::PostgreSQL, "DO $$ BEGIN EXECUTE 'DROP TABLE logs'; END $$"];
    }

    #[DataProvider('builders')]
    public function testItReadsABuilder(Target $target, Statement $builder, string $instead = ''): void
    {
        $refusals = '';

        foreach (new PlannedStep($builder, $target)->statements as $statement) {
            $refusals .= DropGuard::refusal($statement->sql, $target->engine);
        }

        $instead === ''
            ? $this->assertSame('', $refusals)
            : $this->assertStringContainsString($instead, $refusals);
    }

    /** @return iterable<string, array{0: Target, 1: Statement, 2?: string}> */
    public static function builders(): iterable
    {
        foreach ([new Target(new MariaDbDialect('12.3')), new Target(new PostgresDialect('18'))] as $target) {
            $name = $target->engine->name;

            yield "{$name}, a table dropped" => [$target, Table::drop('orders')->ifExists(), 'Keep the table'];

            yield "{$name}, a table truncated" => [$target, Table::truncate('orders'), 'write a DELETE'];

            yield "{$name}, a table renamed" => [$target, Table::alter('orders')->renameTo('sales'), 'Create the new one'];

            yield "{$name}, a column dropped" => [
                $target,
                Table::alter('shop.orders')->addColumn(Column::create('id', DataType::Int))->dropColumn('note'),
                'Keep the column',
            ];

            yield "{$name}, a column renamed" => [$target, Table::alter('orders')->renameColumn('note', 'remark'), 'Create the new one'];

            yield "{$name}, a table altered" => [
                $target,
                Table::alter('orders')
                    ->modifyColumn(Column::create('note', DataType::VarChar)->length(80)->nullable())
                    ->dropConstraint(Check::create('positive'))
                    ->dropIndex('by_note'),
            ];

            yield "{$name}, an index dropped" => [$target, Index::drop('by_note')->table('orders')];

            yield "{$name}, a view dropped" => [$target, View::drop('sales')];

            yield "{$name}, a sequence dropped" => [$target, Sequence::drop('numbers')];

            yield "{$name}, rows deleted" => [$target, Delete::create()->from('orders')];
        }

        yield 'PostgreSQL, a type dropped' => [$target, EnumType::drop('order_status')];

        yield 'PostgreSQL, a type dropped with its columns' => [$target, EnumType::drop('order_status')->cascade(), 'Without CASCADE'];

        yield 'PostgreSQL, a schema dropped' => [$target, Schema::drop('shop'), 'Keep the schema'];

        yield 'PostgreSQL, a schema renamed' => [$target, Schema::alter('shop')->renameTo('store'), 'Create the new one'];
    }

    #[DataProvider('outlines')]
    public function testItGivesTheWordsOfAStatementWithNoCommentsAndNoQuotedText(Engine $engine, string $sql): void
    {
        $this->assertSame('ALTER TABLE shop." ADD note TEXT DEFAULT " ', DropGuard::outline($sql, $engine));
    }

    /** @return iterable<string, array{Engine, string}> */
    public static function outlines(): iterable
    {
        yield 'MariaDB' => [Engine::MariaDB, "ALTER TABLE shop . `drop`\n  ADD note TEXT /* no DROP */ DEFAULT 'DROP'"];

        yield 'PostgreSQL' => [Engine::PostgreSQL, "ALTER TABLE shop . \"drop\"\n  ADD note TEXT -- no DROP\n DEFAULT $$ DROP $$"];
    }

    public function testItNamesTheFileTheStepAndWhatToWrite(): void
    {
        $folder = new TemporaryFolder();

        try {
            $file = $folder->migration("yield new RawSql(pgsql: 'SELECT 1'); yield new RawSql(pgsql: ['SELECT 2', 'DROP TABLE logs']);");

            $this->expectException(InvalidMigrationException::class);
            $this->expectExceptionMessageIs(
                "{$file->path}, step 2: It drops a table, and its rows do not come back. Keep the table, and drop only its foreign keys."
            );

            DropGuard::check(new PlannedMigration($file, new Target(new PostgresDialect('18'))), Engine::PostgreSQL);
        } finally {
            $folder->remove();
        }
    }

    #[DataProvider('longTexts')]
    public function testItReadsLongText(Engine $engine, string $text): void
    {
        $this->assertNull(DropGuard::refusal("SELECT {$text}", $engine));
        $this->assertNotNull(DropGuard::refusal("SELECT {$text}; DROP TABLE logs", $engine));
    }

    /** @return iterable<string, array{Engine, string}> */
    public static function longTexts(): iterable
    {
        $text = str_repeat("it''s; DROP TABLE logs * 1, ", 50_000);

        foreach (Engine::cases() as $engine) {
            yield "{$engine->name}, a string" => [$engine, "'{$text}'"];

            yield "{$engine->name}, a comment" => [$engine, "/*{$text}*/ 1"];
        }

        yield 'PostgreSQL, between dollars' => [Engine::PostgreSQL, "$$ $1 {$text}$$"];
    }
}
