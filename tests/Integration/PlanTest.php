<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Folders;
use Rak200\Migrations\PdoText;
use Rak200\Migrations\Plan;
use Rak200\Migrations\PlannedStep;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Common\Expr;
use Rak200\SqlBuilder\Ddl\Index;
use Rak200\SqlBuilder\Dialect\Dialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_fill;
use function array_map;
use function array_merge;

/**
 * What a plan holds, executed on MariaDB and PostgreSQL.
 *
 * @internal
 */
#[CoversNothing] // it proves that the statements execute; what each class does is the unit suite's
#[Group('database')]
final class PlanTest extends DatabaseTestCase
{
    #[DataProvider('engines')]
    public function testEachKindOfStepExecutes(Engine $engine, bool $recorded): void
    {
        $pdo = $this->connect($engine);
        $target = new Target(Dialect::fromPdo($pdo));
        $migration = new Plan($target, ...new Folders(__DIR__ . '/../Fixtures', 'migrations')->migrations())->migrations[0];
        $statements = $recorded
            ? RecordedMigration::fromPlan($migration)->statements()
            : array_merge(...array_map(static fn (PlannedStep $step): array => $step->statements, $migration->steps));

        try {
            $this->execute($pdo, ...$statements);

            $rows = $pdo->query('SELECT note FROM migrations_plan ORDER BY id');

            $this->assertNotFalse($rows);
            $this->assertSame(["It's ? and ?? and :x!", "Is it 'on'? ?? :x \\!"], $rows->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS migrations_plan');
            $pdo->exec('DROP FUNCTION IF EXISTS migrations_plan_mark');
        }
    }

    /** @return iterable<string, array{Engine, bool}> */
    public static function engines(): iterable
    {
        foreach (Engine::cases() as $engine) {
            yield $engine->name => [$engine, false];

            yield "{$engine->name}, as it is recorded" => [$engine, true];
        }
    }

    public function testABuildersQuestionMarkReachesPostgresAsItsOperator(): void
    {
        $pdo = $this->connect(Engine::PostgreSQL);
        $pdo->exec('CREATE TEMPORARY TABLE migrations_plan_json (id INT, data JSONB)');

        $this->execute($pdo, ...new PlannedStep(
            Index::create('migrations_plan_key')->table('migrations_plan_json')->columns(['id'])->where(Expr::sql('data ?? {key}', key: 'plan')),
            new Target(Dialect::fromPdo($pdo))
        )->statements);

        $index = $pdo->query("SELECT indexdef FROM pg_indexes WHERE indexname = 'migrations_plan_key'");

        $this->assertNotFalse($index);
        $this->assertStringEndsWith("WHERE (data ? 'plan'::text)", (string) $index->fetchColumn());
    }

    /**
     * PDO refuses a statement given more values than it has placeholders, or fewer. So one that runs
     * was counted right, and a PHP that starts to read another way is noticed here.
     */
    #[DataProvider('texts')]
    public function testPdoFindsTheSamePlaceholders(Engine $engine, int $placeholders, string $sql): void
    {
        $pdo = $this->connect($engine);
        $text = new PdoText($sql, $engine);

        $this->assertCount($placeholders, $text->placeholders);
        $this->assertTrue($pdo->prepare($sql)->execute(array_fill(0, $placeholders, '1')));
    }

    /** @return iterable<string, array{Engine, int, string}> */
    public static function texts(): iterable
    {
        yield 'MariaDB, strings' => [Engine::MariaDB, 1, <<<'SQL'
            SELECT 'it''s ?', 'it\'s ?', "?""\"?", '\\', ?, ':x'
            SQL];

        yield 'MariaDB, names and comments' => [Engine::MariaDB, 1, "SELECT 1 AS `a?``:x` -- it's ?\n, /* it's ? */ ? # it's ?"];

        yield 'MariaDB, a label' => [Engine::MariaDB, 0, 'BEGIN NOT ATOMIC l:LOOP LEAVE l; END LOOP; END'];

        yield 'PostgreSQL, strings' => [Engine::PostgreSQL, 1, <<<'SQL'
            SELECT 'it''s ?', E'it''s \' ?', '\', CAST(? AS TEXT), ':x', E'\\'
            SQL];

        yield 'PostgreSQL, text between dollars' => [Engine::PostgreSQL, 1, 'SELECT $$ ? :x $$, $a$ $$ ? $a$, CAST(? AS INT), $é$ ? $é$'];

        yield 'PostgreSQL, names and comments' => [Engine::PostgreSQL, 1, "SELECT 1 AS \"a?\"\":x\" -- it's ?\n, /* it's ? */ CAST(? AS INT)"];

        yield 'PostgreSQL, casts, slices and an operator' => [Engine::PostgreSQL, 1, "SELECT '{}'::jsonb ?? 'a', (ARRAY[1, 2, 3])[1:2], ?::int"];
    }

    private function execute(PDO $pdo, PreparedStatement ...$statements): void
    {
        foreach ($statements as $statement) {
            $statement->bindTo($pdo->prepare($statement->sql))->execute();
        }
    }
}
