<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Migration;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;

use function getenv;

/**
 * A migration's steps, executed on MariaDB and PostgreSQL.
 *
 * An engine's DSN is read from `TEST_MARIADB_DSN` or `TEST_POSTGRES_DSN`, and its account from
 * `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD`. A case skips without its DSN, which is right
 * on a machine with no engines; the pipeline's database job fails on a skip.
 *
 * @internal
 */
#[CoversNothing] // it proves that the steps execute; what each class does is the unit suite's
#[Group('database')]
final class EngineTest extends TestCase
{
    #[DataProvider('engines')]
    public function testTheStepsOfAMigrationExecuteInOrder(string $variable): void
    {
        $dsn = getenv($variable);

        if ($dsn === false) {
            $this->markTestSkipped("{$variable} is not set.");
        }

        $pdo = new PDO($dsn, (string) getenv('TEST_DATABASE_USER'), (string) getenv('TEST_DATABASE_PASSWORD'));
        $migration = new class implements Migration {
            public function up(Dialect $dialect): iterable
            {
                yield Table::create('migrations_first_types')
                    ->column(Column::create('id', DataType::Int)->primaryKey())
                ;

                yield Table::alter('migrations_first_types')
                    ->addColumn(Column::create('name', DataType::VarChar)->length(40))
                ;
            }
        };

        try {
            $dialect = Dialect::fromPdo($pdo);

            foreach ($migration->up($dialect) as $step) {
                $pdo->exec($step->toSql($dialect));
            }

            $pdo->exec("INSERT INTO migrations_first_types (id, name) VALUES (1, 'a')");
            $row = $pdo->query('SELECT name FROM migrations_first_types WHERE id = 1');

            $this->assertNotFalse($row);
            $this->assertSame('a', $row->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS migrations_first_types');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'MariaDB' => ['TEST_MARIADB_DSN'];

        yield 'PostgreSQL' => ['TEST_POSTGRES_DSN'];
    }
}
