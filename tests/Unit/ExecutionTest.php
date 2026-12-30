<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Closure;
use DateTimeImmutable;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Attempt;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Direction;
use Rak200\Migrations\Engine;
use Rak200\Migrations\Exception\FailedMigrationException;
use Rak200\Migrations\Execution;
use Rak200\Migrations\History;
use Rak200\Migrations\Migration;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\PlannedMigration;
use Rak200\Migrations\PlannedReversal;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Retries;
use Rak200\Migrations\Rule;
use Rak200\Migrations\State;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\Migrations\Version;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;
use function array_reverse;
use function array_slice;
use function count;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_repeat;
use function str_starts_with;
use function usleep;
use function var_export;

/**
 * In which order it runs the statements of a migration, or of what undoes it, and writes of it, and what it
 * says when one fails. What the servers then keep is for the database group to prove.
 *
 * @internal
 *
 * @phpstan-import-type Answer from FakePdo
 */
#[CoversClass(Execution::class)]
final class ExecutionTest extends TestCase
{
    /** The error of a table that is not there. */
    private const array MISSING = ['42S02', 1146];

    /** The one of a connection that is lost. */
    private const array LOST = ['HY000', 2006];

    /** What it says when it failed and changed nothing, by its direction. */
    private const array NOTHING = ['up' => 'It failed, and nothing of the migration is left.', 'down' => 'It failed, and nothing was undone.'];

    private const string BLOCKED = ' Until someone settles it with resolve, no migration runs.';

    /** The first steps of a migration, which their builders undo. */
    private const string STEPS = "yield Table::alter('a')->renameTo('b'); yield new RawSql(mariadb: [], pgsql: 'SELECT 1'); yield Table::create('c')->column(Column::create('id', DataType::Int)); ";

    /** What is recorded to undo these, the last one first. */
    private const string UNDOES = '{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"DROP TABLE `c`","parameters":[]}],[],[{"sql":"ALTER TABLE `b` RENAME TO `a`","parameters":[]}]]}';

    private TemporaryFolder $folder;

    /** The server of the last one. */
    private FakePdo $pdo;

    private string $said = '';

    /** @var list<int> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    #[DataProvider('servers')]
    public function testInATransactionItsRowGoesWithTheRest(Direction $direction, Engine $engine): void
    {
        $this->execute($this->planned($direction, self::rows('plans', 'notes'), engine: $engine), engine: $engine);

        $this->assertSame(
            ['set', 'BEGIN', "start {$direction->value} in run 3", 'INSERT plans', 'INSERT notes', 'finish done 2', 'COMMIT'],
            $this->ran()
        );
        $this->assertMatchesRegularExpression('~^20260101000000_a\n  ' . ($direction === Direction::Up ? 'Applied' : 'Undone') . ' in 0\.\d s\.\n$~D', $this->said);
    }

    #[DataProvider('servers')]
    public function testOutsideOneItSaysAfterEachStatementHowFarItGot(Direction $direction, Engine $engine): void
    {
        $body = "yield new RawSql('ALTER TABLE a FORCE', 'ALTER TABLE a FORCE'); yield new RawSql(['ALTER TABLE b FORCE'], ['ALTER TABLE b FORCE']);";

        $this->execute($this->planned($direction, $body, NonTransactionalMigration::class, $engine), engine: $engine);

        $this->assertSame([
            'set',
            'BEGIN', "start {$direction->value} in run 3", 'COMMIT',
            'ALTER TABLE a FORCE', 'BEGIN', 'advance 1', 'COMMIT',
            'ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'COMMIT',
            'BEGIN', 'finish done 2', 'COMMIT',
        ], $this->ran());
    }

    /** @return iterable<string, array{Direction, Engine}> */
    public static function servers(): iterable
    {
        foreach (Engine::cases() as $engine) {
            foreach (Direction::cases() as $direction) {
                yield "{$direction->value} on {$engine->name}" => [$direction, $engine];
            }
        }
    }

    #[DataProvider('directions')]
    public function testOneWithNoStatementIsRecordedToo(Direction $direction): void
    {
        $this->execute($this->planned($direction, 'return [];'));
        $this->assertSame(['set', 'BEGIN', "start {$direction->value} in run 3", 'finish done 0', 'COMMIT'], $this->ran());

        $this->execute($this->planned($direction, 'return [];', NonTransactionalMigration::class));
        $this->assertSame(['set', 'BEGIN', "start {$direction->value} in run 3", 'COMMIT', 'BEGIN', 'finish done 0', 'COMMIT'], $this->ran());
    }

    /** @return iterable<string, array{Direction}> */
    public static function directions(): iterable
    {
        foreach (Direction::cases() as $direction) {
            yield $direction->value => [$direction];
        }
    }

    public function testItRecordsWhatItAppliesAndWhatUndoesIt(): void
    {
        $file = $this->folder->migration("yield new RawSql(['SELECT 1', 'SELECT 2']);", 'blog/20260101000000_a.php', down: "yield new RawSql('SELECT 0');");
        $planned = new PlannedMigration(new MigrationFile($file->path, 'blog'), self::target());

        $this->execute($planned, flags: ['--allow-out-of-order=20260101000000']);

        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());
        $this->assertNotNull($recorded->downSql);
        $this->assertSame(
            [['blog', '20260101000000', 'a', 'up', 3, $recorded->checksum, $recorded->sql, $recorded->downSql, 2, '["RightDatabase off","--allow-out-of-order=20260101000000"]']],
            $this->added()
        );
    }

    /** Of then, whatever its file gives by now. */
    public function testItRecordsWhatWasAppliedWhenItUndoesIt(): void
    {
        $planned = $this->planned(Direction::Down, self::rows('a', 'b', 'c'));
        $this->assertInstanceOf(PlannedReversal::class, $planned);
        $this->folder->remove();
        $this->folder = new TemporaryFolder();

        $this->execute($planned);

        $recorded = $planned->attempt->recorded;
        $this->assertSame([[null, '20260101000000', 'a', 'down', 3, $recorded->checksum, $recorded->sql, $recorded->downSql, 3, '["RightDatabase off"]']], $this->added());
    }

    /** One that ran before it in the same run can have made such a table. */
    #[DataProvider('directions')]
    public function testItAsksAgainForTheTablesWithNoTransactions(Direction $direction): void
    {
        $planned = $this->planned($direction, self::rows('logs'));

        $this->execute($planned, ['SELECT t.table_name' => [['name' => 'logs']], 'SELECT table_name AS name' => []]);

        $this->assertTrue(($planned instanceof PlannedMigration ? $planned : $planned->reversal)->inTransaction);
        $this->assertSame(
            ['set', 'BEGIN', "start {$direction->value} in run 3", 'COMMIT', 'BEGIN', 'INSERT logs', 'COMMIT', 'BEGIN', 'advance 1', 'COMMIT', 'BEGIN', 'finish done 1', 'COMMIT'],
            $this->ran()
        );
    }

    #[DataProvider('directions')]
    public function testWhenItCannotAskNothingOfItRan(Direction $direction): void
    {
        $planned = $this->planned($direction, self::rows('a'));

        $error = $this->failure($planned, ['SELECT t.table_name' => $lost = FakePdo::error(...self::LOST)]);

        $this->assertSame([self::place($planned) . ": Nothing of it ran.\n\nIt failed.", null, $lost], [$error->getMessage(), $error->state, $error->getPrevious()]);
        $this->assertSame(['set'], $this->ran());
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param null|int                                $step    the one that it names
     * @param list<string>                            $ran     from its first transaction on, where "start" is of its direction
     */
    #[DataProvider('wholes')]
    public function testWhenOneInATransactionFails(Direction $direction, array $answers, ?int $step, string $what, ?State $state, array $ran): void
    {
        $planned = $this->planned($direction, self::rows('a', 'b'));

        $error = $this->failure($planned, $answers);

        $sql = $step === null ? '' : "\n\n  INSERT INTO `" . ($step === 1 ? 'a' : 'b') . '` (`id`) VALUES (?)';
        $this->assertSame([self::place($planned, $step) . ": {$what}{$sql}\n\nIt failed.", $state], [$error->getMessage(), $error->state]);
        $this->assertSame([$planned instanceof PlannedMigration ? $planned->file : $planned->attempt, false], [$error->migration, $error->isUndoable]);
        $this->assertSame(['set', ...$ran], $this->ran());
        $this->assertSame("20260101000000_a\n", $this->said);
    }

    /** @return iterable<string, array{Direction, array<string, Answer|Closure(): Answer>, ?int, string, ?State, list<string>}> */
    public static function wholes(): iterable
    {
        $missing = FakePdo::error(...self::MISSING);
        $lost = FakePdo::error(...self::LOST);
        $rows = 'It failed, and rows that it wrote to a table with no transactions stay.' . self::BLOCKED;
        $unknown = 'It failed or was cut short, and that could not be written to the history. Either all of the migration is there, or nothing.';

        foreach (Direction::cases() as $direction) {
            $nothing = self::NOTHING[$direction->value];
            $began = ['BEGIN', "start {$direction->value} in run 3"];
            $failed = [...$began, 'finish failed 0 1146', 'COMMIT'];

            yield "{$direction->value}, at its first statement" => [$direction, ['INSERT INTO `a`' => $missing], 1, $nothing, State::Failed, [...$began, 'INSERT a', 'ROLLBACK', 'warnings', ...$failed]];

            yield "{$direction->value}, at a later one" => [$direction, ['INSERT INTO `b`' => $missing], 2, $nothing, State::Failed, [...$began, 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings', ...$failed]];

            yield "{$direction->value}, at its end" => [$direction, ['COMMIT' => FakePdo::series($missing, true)], null, $nothing, State::Failed, [...$began, 'INSERT a', 'INSERT b', 'finish done 2', 'COMMIT', 'ROLLBACK', 'warnings', ...$failed]];

            yield "{$direction->value}, and rows stay" => [
                $direction,
                ['INSERT INTO `b`' => $missing, 'SHOW WARNINGS' => [['Code' => 1196]]],
                2,
                $rows,
                State::Stopped,
                [...$began, 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings', ...$began, 'finish stopped 1 1146', 'COMMIT'],
            ];

            yield "{$direction->value}, at its end, and rows stay" => [
                $direction,
                ['COMMIT' => FakePdo::series($missing, true), 'SHOW WARNINGS' => [['Code' => 1196]]],
                null,
                $rows,
                State::Stopped,
                [...$began, 'INSERT a', 'INSERT b', 'finish done 2', 'COMMIT', 'ROLLBACK', 'warnings', ...$began, 'finish stopped 2 1146', 'COMMIT'],
            ];

            yield "{$direction->value}, as its connection is lost" => [$direction, ['INSERT INTO `b`' => $lost, 'ROLLBACK' => $lost, 'SHOW WARNINGS' => $lost], 2, $unknown, null, [...$began, 'INSERT a', 'INSERT b', 'ROLLBACK', 'warnings']];

            yield "{$direction->value}, and the history cannot be written" => [$direction, ['INSERT INTO `app`.`migrations_history`' => $missing], null, $unknown, null, [...$began, 'ROLLBACK', 'warnings', ...$began, 'ROLLBACK']];
        }
    }

    /** Its rows alone can be there then, and not what else it did. */
    public function testItRecordsThatWhatStoppedWasInATransaction(): void
    {
        $planned = $this->planned(Direction::Up, self::rows('a'));
        $missing = FakePdo::error(...self::MISSING);

        $this->failure($planned, ['INSERT INTO `a`' => $missing, 'SHOW WARNINGS' => [['Code' => 1196]]], ['more']);
        $this->assertSame(['["RightDatabase off","more"]', '["RightDatabase off","more","in a transaction"]'], $this->flags());

        $this->failure($planned, ['INSERT INTO `a`' => $missing], ['more']);
        $this->assertSame(['["RightDatabase off","more"]', '["RightDatabase off","more"]'], $this->flags());
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param null|int                                $step    the one that it names
     * @param list<string>                            $ran     after its row was added
     */
    #[DataProvider('parts')]
    public function testWhenOneOutsideATransactionFails(Direction $direction, array $answers, ?int $step, string $what, State $state, array $ran): void
    {
        $planned = $this->planned($direction, "yield new RawSql('ALTER TABLE a FORCE'); yield new RawSql(['ALTER TABLE b FORCE', 'ALTER TABLE c FORCE']);");

        $error = $this->failure($planned, $answers);

        $sql = $step === null ? '' : "\n\n  ALTER TABLE " . ($step === 1 ? 'a' : 'b') . ' FORCE';
        $this->assertSame([self::place($planned, $step) . ": {$what}{$sql}\n\nIt failed.", $state], [$error->getMessage(), $error->state]);
        $this->assertSame(['set', 'BEGIN', "start {$direction->value} in run 3", 'COMMIT', ...$ran], $this->ran());
        $this->assertSame("20260101000000_a\n", $this->said);
    }

    /** @return iterable<string, array{Direction, array<string, Answer|Closure(): Answer>, ?int, string, State, list<string>}> */
    public static function parts(): iterable
    {
        $missing = FakePdo::error(...self::MISSING);
        $lost = FakePdo::error(...self::LOST);
        $first = ['ALTER TABLE a FORCE', 'BEGIN', 'advance 1', 'COMMIT'];
        $rest = ['ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'COMMIT', 'ALTER TABLE c FORCE', 'BEGIN', 'advance 3', 'COMMIT'];
        $unknown = 'It failed or was cut short, and that could not be written to the history.' . self::BLOCKED;

        foreach (Direction::cases() as $direction) {
            yield "{$direction->value}, at its first statement" => [$direction, ['ALTER TABLE a' => $missing], 1, self::NOTHING[$direction->value], State::Failed, ['ALTER TABLE a FORCE', 'ROLLBACK', 'BEGIN', 'finish failed 0 1146', 'COMMIT']];

            yield "{$direction->value}, at a later one" => [$direction, ['ALTER TABLE b' => $missing], 2, 'It failed, and a part of the migration is there, or can be. Before this statement, 1 of 3 ran.' . self::BLOCKED, State::Stopped, [...$first, 'ALTER TABLE b FORCE', 'ROLLBACK', 'BEGIN', 'finish stopped 1 1146', 'COMMIT']];

            yield "{$direction->value}, as its connection is lost" => [$direction, ['ALTER TABLE a' => $lost, 'ROLLBACK' => $lost], 1, $unknown, State::Running, ['ALTER TABLE a FORCE', 'ROLLBACK']];

            yield "{$direction->value}, and that cannot be written" => [$direction, ['ALTER TABLE a' => $missing, 'UPDATE `app`.`migrations_history` SET state = ' => $lost], 1, $unknown, State::Running, ['ALTER TABLE a FORCE', 'ROLLBACK', 'BEGIN', 'finish failed 0 1146', 'ROLLBACK']];

            yield "{$direction->value}, after a statement ran" => [$direction, ['UPDATE `app`.`migrations_history` SET statements_done' => FakePdo::series(1, $lost)], 2, 'It ran, and that could not be written to the history.' . self::BLOCKED, State::Running, [...$first, 'ALTER TABLE b FORCE', 'BEGIN', 'advance 2', 'ROLLBACK']];

            yield "{$direction->value}, after all of them ran" => [$direction, ['UPDATE `app`.`migrations_history` SET state = ' => $lost], null, 'All of it ran, and that could not be written to the history.' . self::BLOCKED, State::Running, [...$first, ...$rest, 'BEGIN', 'finish done 3', 'ROLLBACK']];
        }
    }

    /**
     * Whatever can be done with it, the history has what undoes the steps that ran.
     *
     * @param string $step the one that fails
     */
    #[TestWith(["yield new RawSql(['ALTER TABLE d FORCE', 'ALTER TABLE e FORCE']);", 'ALTER TABLE d', 'ALTER TABLE d FORCE'])]
    #[TestWith(["yield Insert::create()->into('d')->columns('id')->values(1);", 'INSERT INTO `d`', 'INSERT INTO `d` (`id`) VALUES (?)'])]
    public function testWhenItStopsBetweenTwoStepsTheOnesThatRanCanBeUndone(string $step, string $start, string $sql): void
    {
        $planned = $this->planned(Direction::Up, self::STEPS . $step);
        $total = count($planned instanceof PlannedMigration ? $planned->statements() : []);
        $answers = [$start => FakePdo::error(...self::MISSING)];
        $said = ": It failed, and a part of the migration is there. Before this statement, 2 of {$total} ran.";

        $error = $this->failure($planned, $answers, ['more'], isDevelopment: true);
        $this->assertSame([self::place($planned, 4) . "{$said} Until down undoes that part, or someone settles it with resolve, no migration runs.\n\n  {$sql}\n\nIt failed.", State::Stopped, true], [$error->getMessage(), $error->state, $error->isUndoable]);
        $this->assertSame([[self::UNDOES, '["RightDatabase off","more","between steps"]', 7, 'running']], $this->between());
        // Both at once, so that no one stopped with what undoes all of it.
        $this->assertSame(['BEGIN', 'between steps', 'finish stopped 2 1146', 'COMMIT'], array_slice($this->ran(), -4));

        $error = $this->failure($planned, $answers, ['more']);
        $this->assertSame([self::place($planned, 4) . $said . self::BLOCKED . "\n\n  {$sql}\n\nIt failed.", State::Stopped, false], [$error->getMessage(), $error->state, $error->isUndoable]);
        $this->assertSame([[self::UNDOES, '["RightDatabase off","more","between steps"]', 7, 'running']], $this->between());
    }

    /**
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param int                                     $done    how many ran before it
     */
    #[DataProvider('unclear')]
    public function testWhereItStoppedElsewhereAPersonHasToSettleIt(string $body, array $answers, int $done, ?string $down = null, Direction $direction = Direction::Up): void
    {
        $planned = $down === null
            ? $this->planned($direction, $body)
            : new PlannedMigration($this->folder->migration($body, '20260101000000_a.php', down: $down), self::target());

        $error = $this->failure($planned, $answers, isDevelopment: true);

        $this->assertSame([State::Stopped, false], [$error->state, $error->isUndoable]);
        $this->assertMatchesRegularExpression("~: It failed, and a part of the migration is there, or can be\\. Before this statement, {$done} of \\d ran\\." . self::BLOCKED . "\n~", $error->getMessage());
        $this->assertSame([], $this->between());
        $this->assertSame(['BEGIN', "finish stopped {$done} 1146", 'COMMIT'], array_slice($this->ran(), -3));
    }

    /** @return iterable<string, array{0: string, 1: array<string, Answer>, 2: int, 3?: ?string, 4?: Direction}> */
    public static function unclear(): iterable
    {
        $missing = FakePdo::error(...self::MISSING);
        $fails = ['ALTER TABLE d' => $missing];

        yield 'at a statement that can have left something' => [self::STEPS . "yield new RawSql('CALL p()');", ['CALL' => $missing], 2];

        yield 'at one that left rows' => [self::STEPS . "yield Insert::create()->into('d')->columns('id')->values(1);", ['INSERT INTO `d`' => $missing, 'SHOW WARNINGS' => [['Code' => 1196]]], 2];

        yield 'inside a step' => [self::STEPS . "yield new RawSql(['ALTER TABLE e FORCE', 'ALTER TABLE d FORCE']);", $fails, 3];

        yield 'after a step that does not say what undoes it' => [self::STEPS . "yield new RawSql('ALTER TABLE e FORCE'); yield new RawSql('ALTER TABLE d FORCE');", $fails, 3];

        yield 'with a down() of its own' => [self::STEPS . "yield new RawSql('ALTER TABLE d FORCE');", $fails, 2, "yield Table::drop('c'); yield Table::alter('b')->renameTo('a');"];

        yield 'while it was undone' => [self::STEPS . "yield new RawSql('ALTER TABLE d FORCE');", $fails, 2, null, Direction::Down];
    }

    /** @param string $change what cannot be written of it */
    #[TestWith(['down_sql'])]
    #[TestWith(['state'])]
    public function testWhenItsStopCannotBeWrittenNothingIsUndoable(string $change): void
    {
        $planned = $this->planned(Direction::Up, self::STEPS . "yield new RawSql('ALTER TABLE d FORCE');");

        $error = $this->failure($planned, ['ALTER TABLE d' => FakePdo::error(...self::MISSING), "UPDATE `app`.`migrations_history` SET {$change} = " => FakePdo::error(...self::LOST)], isDevelopment: true);

        $this->assertSame([State::Running, false], [$error->state, $error->isUndoable]);
        $this->assertStringContainsString(': It failed or was cut short, and that could not be written to the history.' . self::BLOCKED, $error->getMessage());
        $this->assertSame('ROLLBACK', array_slice($this->ran(), -1)[0]);
    }

    #[DataProvider('directions')]
    public function testNothingRunsBeforeItsRowIsThere(Direction $direction): void
    {
        $planned = $this->planned($direction, "yield new RawSql('ALTER TABLE a FORCE');");

        $error = $this->failure($planned, ['INSERT INTO `app`.`migrations_history`' => FakePdo::error(...self::MISSING)]);

        $this->assertSame([self::place($planned) . ": Nothing of it ran, since the history could not be written.\n\nIt failed.", null], [$error->getMessage(), $error->state]);
        $this->assertSame(['set', 'BEGIN', "start {$direction->value} in run 3", 'ROLLBACK'], $this->ran());
    }

    public function testAFirstStatementThatCanHaveLeftAPartBlocksTheNextRun(): void
    {
        $planned = $this->planned(Direction::Up, "yield new RawSql('CALL p()');");

        $error = $this->failure($planned, ['CALL' => FakePdo::error(...self::MISSING)]);

        $this->assertSame([self::place($planned, 1) . ': It failed, and a part of the migration is there, or can be. Before this statement, 0 of 1 ran.' . self::BLOCKED . "\n\n  CALL p()\n\nIt failed.", State::Stopped], [$error->getMessage(), $error->state]);
        $this->assertContains('finish stopped 0 1146', $this->ran());
    }

    public function testATransactionThatAProcedureLeavesOpenIsUndone(): void
    {
        $planned = $this->planned(Direction::Up, "yield new RawSql('CALL p()');");

        $error = $this->failure($planned, ['CALL' => fn (): bool => $this->pdo->beginTransaction()]);

        $this->assertSame([self::place($planned, 1) . ': It failed, and a part of the migration is there, or can be. Before this statement, 0 of 1 ran.' . self::BLOCKED . "\n\n  CALL p()\n\nIt left a transaction open. It needs a COMMIT at its end.", State::Stopped], [$error->getMessage(), $error->state]);
        // The BEGIN after it is the procedure's.
        $this->assertSame(['set', 'BEGIN', 'start up in run 3', 'COMMIT', 'CALL p()', 'BEGIN', 'ROLLBACK', 'BEGIN', 'finish stopped 0', 'COMMIT'], $this->ran());
    }

    /** @param class-string<Migration> $interface */
    #[DataProvider('interfaces')]
    public function testWhatWaitedForALockIsTriedAgain(string $interface): void
    {
        $this->execute(
            $this->planned(Direction::Up, self::rows('a'), $interface),
            ['INSERT INTO `a`' => FakePdo::series(FakePdo::error('HY000', 1205), FakePdo::error('40001', 1213), 1)]
        );

        $this->assertSame([1, 2], $this->pauses);
        $this->assertContains('finish done 1', $this->ran());
    }

    /** @return iterable<string, array{class-string<Migration>}> */
    public static function interfaces(): iterable
    {
        yield 'in a transaction' => [Migration::class];

        yield 'outside one' => [NonTransactionalMigration::class];
    }

    /** A second try that fails before its first statement is not at the one where the first gave up. */
    public function testWhereItFailedIsWhereTheLastTryDid(): void
    {
        $planned = $this->planned(Direction::Up, self::rows('a', 'b'));

        $error = $this->failure($planned, [
            'INSERT INTO `b`' => FakePdo::error('HY000', 1205),
            'INSERT INTO `app`.`migrations_history`' => FakePdo::series(7, FakePdo::error(...self::MISSING), 7),
        ]);

        $this->assertSame(self::place($planned) . ": It failed, and nothing of the migration is left.\n\nIt failed.", $error->getMessage());
    }

    #[DataProvider('texts')]
    public function testItShowsTheStatementWithNoValueAndNothingThatATerminalWouldObey(string $sql, string $shown): void
    {
        $planned = $this->planned(Direction::Up, "yield Update::create()->table('a')->set('b', 'a secret'); yield new RawSql(" . var_export($sql, true) . ');', NonTransactionalMigration::class);

        $error = $this->failure($planned, [$sql => FakePdo::error('HY000', 1064, "No.\x1B[2K")]);

        $this->assertSame(self::place($planned, 2) . ': It failed, and a part of the migration is there, or can be. Before this statement, 1 of 2 ran.' . self::BLOCKED . "\n\n{$shown}\n\nNo.\\u{1B}[2K", $error->getMessage());

        $error = $this->failure($planned, ['UPDATE `a`' => FakePdo::error(...self::MISSING)]);

        $this->assertStringContainsString('UPDATE `a` SET `b` = ?', $error->getMessage());
        $this->assertStringNotContainsString('a secret', $error->getMessage());
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'on more than one line' => ["\n    ALTER TABLE a\n        ADD b INT\n", "  ALTER TABLE a\n          ADD b INT"];

        yield 'with what a terminal would obey' => ["ALTER TABLE a /* \x1B[2K */ FORCE", '  ALTER TABLE a /* \u{1B}[2K */ FORCE'];

        yield 'with bytes that are no text' => ["ALTER TABLE a COMMENT 'caf\xE9'", "  ALTER TABLE a COMMENT 'caf\\xE9'"];

        $long = 'ALTER TABLE a COMMENT ' . str_repeat('é', 978);

        yield 'as long as it can be' => [$long, "  {$long}"];

        yield 'longer than that' => ["{$long}é", '  ALTER TABLE a COMMENT ' . str_repeat('é', 977) . '…'];
    }

    /** @param class-string<Migration> $interface */
    #[DataProvider('interfaces')]
    public function testItRecordsHowLongItTook(string $interface): void
    {
        $planned = $this->planned(Direction::Up, self::rows('a'), $interface);
        $slow = static fn (bool|PDOException $answer): Closure => static function () use ($answer): bool|PDOException {
            usleep(60_000);

            return $answer;
        };

        $this->execute($planned, ['INSERT INTO `a`' => $slow(true)]);
        $this->assertFinished(0.05, 0.5);
        $this->assertStringEndsWith("  Applied in 0.1 s.\n", $this->said);

        $this->failure($planned, ['INSERT INTO `a`' => $slow(FakePdo::error(...self::MISSING))]);
        $this->assertFinished(0.05, 0.5);
    }

    /** Asserts how long the attempt took that was written last, in seconds. */
    private function assertFinished(float $least, float $most): void
    {
        foreach (array_reverse($this->pdo->ran) as [$sql, $values]) {
            if (str_starts_with($sql, 'UPDATE `app`.`migrations_history` SET state = ')) {
                $this->assertGreaterThanOrEqual($least * 1000, $values[2]);
                $this->assertLessThan($most * 1000, $values[2]);

                return;
            }
        }

        $this->fail('It did not end.');
    }

    /** The body of a method that adds a row to each table, which both servers run in a transaction. */
    private static function rows(string ...$tables): string
    {
        $body = '';

        foreach ($tables as $table) {
            $body .= "yield Insert::create()->into('{$table}')->columns('id')->values(1); ";
        }

        return $body;
    }

    private static function target(Engine $engine = Engine::MariaDB): Target
    {
        return new Target($engine === Engine::MariaDB ? new MariaDbDialect('12.3.4') : new PostgresDialect('18.7'));
    }

    /**
     * A migration that is going to be applied, or one that is going to be undone, with what runs for that.
     *
     * @param string                  $body      of its `up()`, or of its `down()`
     * @param class-string<Migration> $interface
     */
    private function planned(Direction $direction, string $body, string $interface = Migration::class, Engine $engine = Engine::MariaDB): PlannedMigration|PlannedReversal
    {
        $file = '20260101000000_a.php';

        if ($direction === Direction::Up) {
            return new PlannedMigration($this->folder->migration($body, $file, $interface), self::target($engine));
        }

        $planned = new PlannedMigration($this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 1');", $file, $interface, $body), self::target($engine));
        $recorded = RecordedMigration::fromPlan($planned, $planned->reversal());
        $time = new DateTimeImmutable('2026-12-26 14:18:40');

        return new PlannedReversal(
            new Attempt(5, null, new Version('20260101000000'), 'a', Direction::Up, State::Done, 3, $recorded, 1, 1, null, $time, $time, ['resolve']),
            $recorded->reversal() ?? self::fail('Nothing undoes it.')
        );
    }

    /** How a message starts that is of one of them, or of a step of it. */
    private static function place(PlannedMigration|PlannedReversal $planned, ?int $step = null): string
    {
        $at = $step === null ? '' : ", step {$step}";

        return $planned instanceof PlannedMigration ? "{$planned->file->path}{$at}" : '20260101000000_a' . ($step === null ? '' : "{$at} of what undoes it");
    }

    /**
     * Runs it as a part of the third run, on a server with nothing in its way unless the answers say more.
     *
     * @param array<string, Answer|Closure(): Answer> $answers
     * @param list<string>                            $flags
     */
    private function execute(PlannedMigration|PlannedReversal $planned, array $answers = [], array $flags = [], Engine $engine = Engine::MariaDB, bool $isDevelopment = false): void
    {
        $answers += [
            'SELECT t.table_name' => [],
            'INSERT INTO `app`.`migrations_history`' => 7,
            'INSERT INTO "migrations"."history"' => 7,
            'UPDATE `app`.`migrations_history`' => 1,
            'UPDATE "migrations"."history"' => 1,
            'SHOW WARNINGS' => [],
        ];
        $this->said = '';
        $this->pauses = [];
        $this->pdo = match ($engine) {
            Engine::MariaDB => new FakePdo('mysql', '12.3.4-MariaDB', ['SELECT CONCAT(' => 'db-1/app'] + $answers),
            Engine::PostgreSQL => new FakePdo('pgsql', '18.7', ['SELECT CONCAT(' => '7412/app'] + $answers),
        };
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $database = new Database(new Connection($this->pdo, 'test'), $policy);
        $this->pdo->ran = [];
        $retries = new Retries($database, static function (): void {}, function (int $seconds): void {
            $this->pauses[] = $seconds;
        });

        $history = new History($database, $policy);
        $execution = $isDevelopment
            ? new Execution($database, $history, $retries, $planned, 3, $flags, false)
            : new Execution($database, $history, $retries, $planned, 3, $flags);
        $execution->run(function (string $text): void {
            $this->said .= $text;
        });
    }

    /**
     * Runs one that fails, and gives what it throws.
     *
     * @param array<string, Answer|Closure(): Answer> $answers what fails
     * @param list<string>                            $flags
     */
    private function failure(PlannedMigration|PlannedReversal $planned, array $answers, array $flags = [], bool $isDevelopment = false): FailedMigrationException
    {
        try {
            $this->execute($planned, $answers, $flags, isDevelopment: $isDevelopment);
        } catch (FailedMigrationException $error) {
            return $error;
        }

        $this->fail('It did not fail.');
    }

    /** @return list<list<null|int|string>> what it wrote of each one that stopped between two steps: what undoes these, the flags, and which row it is */
    private function between(): array
    {
        $parts = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'UPDATE `app`.`migrations_history` SET down_sql = ')) {
                $parts[] = $values;
            }
        }

        return $parts;
    }

    /** @return list<null|int|string> the flags of each row that it added */
    private function flags(): array
    {
        return array_map(static fn (array $row): int|string|null => $row[9], $this->added());
    }

    /** @return list<array{null|int|string, null|int|string, null|int|string, null|int|string, null|int|string, null|int|string, null|int|string, null|int|string, null|int|string, null|int|string}> of each row that it added: which migration, the direction, the run, its SQL, what undoes it, how many statements it has, and its flags */
    private function added(): array
    {
        $rows = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            if (str_starts_with($sql, 'INSERT INTO `app`.`migrations_history`')) {
                $rows[] = [$values[0], $values[1], $values[2], $values[3], $values[5], $values[6], $values[10], $values[11], $values[14], $values[19]];
            }
        }

        return $rows;
    }

    /** @return list<string> what ran on the server but for what it only asks, in short where it is not of the migration */
    private function ran(): array
    {
        $ran = [];

        foreach ($this->pdo->ran as [$sql, $values]) {
            $said = match (true) {
                str_starts_with($sql, 'SET NAMES'), str_starts_with($sql, 'SELECT set_config') => 'set',
                preg_match('~^INSERT INTO \S+history\W~', $sql) === 1 => "start {$values[3]} in run {$values[5]}",
                preg_match('~^UPDATE \S+history\W SET statements_done~', $sql) === 1 => "advance {$values[0]}",
                preg_match('~^UPDATE \S+history\W SET down_sql~', $sql) === 1 => 'between steps',
                preg_match('~^UPDATE \S+history\W SET state~', $sql) === 1 => rtrim("finish {$values[0]} {$values[1]} {$values[3]}"),
                str_starts_with($sql, 'SHOW WARNINGS') => 'warnings',
                str_starts_with($sql, 'SELECT '), str_starts_with($sql, 'USE ') => null,
                default => (string) preg_replace('~^INSERT INTO .(\w+)\W.+$~', 'INSERT $1', $sql),
            };

            if ($said !== null) {
                $ran[] = $said;
            }
        }

        return $ran;
    }
}
