<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Folders;
use Rak200\Migrations\PdoText;
use Rak200\Migrations\Plan;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Dialect;

use function array_fill;
use function getenv;

/**
 * What a plan holds, executed on MariaDB and PostgreSQL.
 *
 * An engine's DSN is read from `TEST_MARIADB_DSN` or `TEST_POSTGRES_DSN`, and its account from
 * `TEST_DATABASE_USER` and `TEST_DATABASE_PASSWORD`. A case skips without its DSN, which is right
 * on a machine with no engines; the pipeline's database job fails on a skip.
 *
 * @internal
 */
#[CoversNothing] // it proves that the statements execute; what each class does is the unit suite's
#[Group('database')]
final class PlanTest extends TestCase
{
    #[DataProvider('engines')]
    public function testEachKindOfStepExecutes(string $variable): void
    {
        $pdo = $this->connect($variable);
        $target = new Target(Dialect::fromPdo($pdo));
        $plan = new Plan($target, ...new Folders(__DIR__ . '/../Fixtures', 'migrations')->migrations());

        try {
            foreach ($plan->migrations[0]->steps as $step) {
                $this->execute($pdo, $step);
            }

            $rows = $pdo->query('SELECT note FROM migrations_plan ORDER BY id');

            $this->assertNotFalse($rows);
            $this->assertSame(["It's ? and ?? and :x!", "Is it 'on'? ?? :x \\!"], $rows->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS migrations_plan');
            $pdo->exec('DROP FUNCTION IF EXISTS migrations_plan_mark');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'MariaDB' => ['TEST_MARIADB_DSN'];

        yield 'PostgreSQL' => ['TEST_POSTGRES_DSN'];
    }

    public function testABuildersQuestionMarkReachesPostgresAsItsOperator(): void
    {
        $pdo = $this->connect('TEST_POSTGRES_DSN');
        $pdo->exec('CREATE TEMPORARY TABLE migrations_plan_json (id INT, data JSONB)');

        $this->execute($pdo, new PlannedStep(
            Index::create('migrations_plan_key')->table('migrations_plan_json')->columns(['id'])->where(Expr::sql('data ?? {key}', key: 'plan')),
            new Target(Dialect::fromPdo($pdo))
        ));

        $index = $pdo->query("SELECT indexdef FROM pg_indexes WHERE indexname = 'migrations_plan_key'");

        $this->assertNotFalse($index);
        $this->assertStringEndsWith("WHERE (data ? 'plan'::text)", (string) $index->fetchColumn());
    }

    /**
     * PDO refuses a statement given more values than it has placeholders, or fewer. So one that runs
     * was counted right, and a PHP that starts to read another way is noticed here.
     */
    #[DataProvider('texts')]
    public function testPdoFindsTheSamePlaceholders(string $variable, int $placeholders, string $sql): void
    {
        $pdo = $this->connect($variable);
        $text = new PdoText($sql, new Target(Dialect::fromPdo($pdo))->engine);

        $this->assertSame($placeholders, $text->placeholders);
        $this->assertTrue($pdo->prepare($sql)->execute(array_fill(0, $placeholders, '1')));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function texts(): iterable
    {
        yield 'MariaDB, strings' => ['TEST_MARIADB_DSN', 1, <<<'SQL'
            SELECT 'it''s ?', 'it\'s ?', "?""\"?", '\\', ?, ':x'
            SQL];

        yield 'MariaDB, names and comments' => ['TEST_MARIADB_DSN', 1, "SELECT 1 AS `a?``:x` -- it's ?\n, /* it's ? */ ? # it's ?"];

        yield 'MariaDB, a label' => ['TEST_MARIADB_DSN', 0, 'BEGIN NOT ATOMIC l:LOOP LEAVE l; END LOOP; END'];

        yield 'PostgreSQL, strings' => ['TEST_POSTGRES_DSN', 1, <<<'SQL'
            SELECT 'it''s ?', E'it''s \' ?', '\', CAST(? AS TEXT), ':x', E'\\'
            SQL];

        yield 'PostgreSQL, text between dollars' => ['TEST_POSTGRES_DSN', 1, 'SELECT $$ ? :x $$, $a$ $$ ? $a$, CAST(? AS INT), $é$ ? $é$'];

        yield 'PostgreSQL, names and comments' => ['TEST_POSTGRES_DSN', 1, "SELECT 1 AS \"a?\"\":x\" -- it's ?\n, /* it's ? */ CAST(? AS INT)"];

        yield 'PostgreSQL, casts, slices and an operator' => ['TEST_POSTGRES_DSN', 1, "SELECT '{}'::jsonb ?? 'a', (ARRAY[1, 2, 3])[1:2], ?::int"];
    }

    /** Skips without the engine's DSN. The connection prepares on the server, as a run will. */
    private function connect(string $variable): PDO
    {
        $dsn = getenv($variable);

        if ($dsn === false) {
            $this->markTestSkipped("{$variable} is not set.");
        }

        return new PDO($dsn, (string) getenv('TEST_DATABASE_USER'), (string) getenv('TEST_DATABASE_PASSWORD'), [
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function execute(PDO $pdo, PlannedStep $step): void
    {
        foreach ($step->statements as $statement) {
            $statement->bindTo($pdo->prepare($statement->sql))->execute();
        }
    }
}
