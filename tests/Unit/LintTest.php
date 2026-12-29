<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Lint;
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Target;
use Rak200\Migrations\Tests\Fixtures\TemporaryFolder;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;

use function array_map;
use function var_export;

/**
 * @internal
 */
#[CoversClass(Lint::class)]
final class LintTest extends TestCase
{
    private const string REQUIRED = 'It adds a column that takes no NULL and has no default, and the code still running does not fill it. Let it take NULL, or give it a default.';

    private const string LOCKED = 'It writes rows while a table altered before them is locked, and the site waits for both. Write them in a migration of their own.';

    private TemporaryFolder $folder;

    protected function setUp(): void
    {
        $this->folder = new TemporaryFolder();
    }

    protected function tearDown(): void
    {
        $this->folder->remove();
    }

    public function testItFindsNothingInAGoodMigration(): void
    {
        $lint = $this->lint("yield new RawSql('ALTER TABLE a ADD b INT', 'ALTER TABLE a ADD b INT');");

        $this->assertSame([], $lint->errors);
        $this->assertSame([], $lint->warnings);
    }

    public function testItSaysEveryErrorOnceAndTheEngineOfOneThatIsNotOfAll(): void
    {
        $files = [
            $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 1'); yield 1;", '20260101000000_a.php'),
            $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 1');", '20260101000001_b.php'),
            $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT ?');", '20260101000002_c.php'),
        ];

        $lint = new Lint(self::targets(), $files);

        $this->assertCount(2, $lint->errors);
        $this->assertSame("{$files[0]->path}, step 2: A step is a builder of a statement, or a RawSql, and this is int.", $lint->errors[0]);
        $this->assertStringStartsWith("{$files[2]->path}, step 1: Its placeholders and its values do not match, 1 to 0", $lint->errors[1]);
        $this->assertStringEndsWith(' (on PostgreSQL)', $lint->errors[1]);
    }

    public function testWithOneServerItDoesNotNameIt(): void
    {
        $file = $this->folder->migration('yield new RawSql(pgsql: []);');

        $lint = new Lint([new Target(new MariaDbDialect('12.3'))], [$file]);

        $this->assertSame(
            ["{$file->path}, step 1: The raw SQL has nothing for MariaDB. Give it as mariadb:, or an empty list when there is nothing to run there."],
            $lint->errors
        );
    }

    public function testADropIsAnErrorUnlessTheProjectTurnedTheRuleOff(): void
    {
        $file = $this->folder->migration("yield new RawSql('DROP TABLE a', 'DROP TABLE a');");

        $this->assertCount(1, new Lint(self::targets(), [$file])->errors);
        $this->assertCount(0, new Lint(self::targets(), [$file], [Rule::NoDrop])->errors);
    }

    public function testWhatIsWrongInADownIsAnErrorAndToHaveNoneIsNot(): void
    {
        $file = $this->folder->migration("yield new RawSql('SELECT 1', 'SELECT 1');", down: "yield new RawSql('SELECT 1', 'SELECT ?');");

        $errors = new Lint(self::targets(), [$file])->errors;

        $this->assertCount(1, $errors);
        $this->assertStringStartsWith("{$file->path}, step 1 of down(): Its placeholders and its values do not match, 1 to 0", $errors[0]);
        $this->assertStringEndsWith(' (on PostgreSQL)', $errors[0]);
        $this->assertSame([], $this->lint("yield new RawSql('SELECT 1', 'SELECT 1');")->warnings);
    }

    public function testItWarnsOfOneThatAsksForNoTransactionOnBothServers(): void
    {
        $file = $this->folder->migration("yield new RawSql(['SELECT 1', 'UPDATE a SET b = 1'], ['ALTER TABLE a ADD b INT', 'UPDATE a SET b = 1']);", interface: NonTransactionalMigration::class);

        $this->assertSame(
            ["{$file->path}: Its 2 statements run outside a transaction, and when one fails the ones before it stay. Give each a migration of its own."],
            new Lint(self::targets(), [$file])->warnings
        );
    }

    /** @param list<string> $risks */
    #[DataProvider('risky')]
    public function testItWarnsOfWhatIsRisky(string $body, array $risks): void
    {
        $path = "{$this->folder->path}/20261216143000_a.php";
        $lint = $this->lint($body);

        $this->assertSame([], $lint->errors);
        $this->assertSame(array_map(static fn (string $risk): string => $path . $risk, $risks), $lint->warnings);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function risky(): iterable
    {
        yield 'two statements, in one step' => [
            "yield new RawSql(['CREATE TABLE a (b INT)', 'CREATE TABLE c (d INT)'], 'SELECT 1');",
            [': Its 2 statements run outside a transaction, and when one fails the ones before it stay. Give each a migration of its own. (on MariaDB)'],
        ];

        yield 'one statement in each of three steps' => [
            "yield Table::alter('a')->dropIndex('b'); yield new RawSql('SELECT 1', []); yield new RawSql('SELECT 2', []);",
            [': Its 3 statements run outside a transaction, and when one fails the ones before it stay. Give each a migration of its own. (on MariaDB)'],
        ];

        yield 'rows after a change to a table, which is said of the first' => [
            "yield new RawSql([], 'alter table a add b int'); yield new RawSql([], 'SELECT 1'); yield new RawSql([], 'update a set b = 1'); yield new RawSql([], 'DELETE FROM a');",
            [', step 3: ' . self::LOCKED . ' (on PostgreSQL)'],
        ];

        yield 'rows between two changes, and after both' => [
            "yield new RawSql([], ['ALTER TABLE a ADD b INT', 'INSERT INTO a VALUES (1)']); yield new RawSql([], ['ALTER TABLE a ADD c INT', 'WITH d AS (SELECT 1) UPDATE a SET c = 1']);",
            [', step 1: ' . self::LOCKED . ' (on PostgreSQL)', ', step 2: ' . self::LOCKED . ' (on PostgreSQL)'],
        ];

        yield 'rows before a change' => [
            "yield new RawSql([], 'UPDATE a SET b = 1'); yield new RawSql([], 'ALTER TABLE a ALTER b SET NOT NULL');",
            [],
        ];

        yield 'rows of a new table' => [
            "yield new RawSql([], 'CREATE TABLE a (b INT)'); yield new RawSql([], 'INSERT INTO a VALUES (1)');",
            [],
        ];

        yield 'words of a string, which change nothing' => [
            "yield new RawSql([], \"COMMENT ON TABLE a IS 'ALTER TABLE'\"); yield new RawSql([], 'UPDATE a SET b = 1');",
            [],
        ];

        yield 'a column that the code still running does not fill' => [
            "yield Table::alter('a')->addColumn(Rak200\\SqlBuilder\\Ddl\\Column::create('b', Rak200\\SqlBuilder\\Ddl\\Enum\\DataType::Int)->nullable(false));",
            [', step 1: ' . self::REQUIRED],
        ];

        yield 'one of them on an engine alone' => [
            "yield new RawSql([], []); yield new RawSql('ALTER TABLE a ADD b INT UNSIGNED NOT NULL', []);",
            [', step 2: ' . self::REQUIRED . ' (on MariaDB)'],
        ];

        yield 'two of them in one step, which is said once' => [
            "yield new RawSql([], ['ALTER TABLE a ADD b INT NOT NULL', 'ALTER TABLE a ADD c INT NOT NULL']);",
            [', step 1: ' . self::REQUIRED . ' (on PostgreSQL)'],
        ];
    }

    #[DataProvider('columns')]
    public function testItKnowsAColumnThatHasToBeFilled(bool $required, string $sql): void
    {
        $file = $this->folder->migration('yield new RawSql(pgsql: ' . var_export($sql, true) . ');');

        $lint = new Lint([new Target(new PostgresDialect('18'))], [$file]);

        $this->assertSame([], $lint->errors);
        $this->assertSame($required ? ["{$file->path}, step 1: " . self::REQUIRED] : [], $lint->warnings);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function columns(): iterable
    {
        yield 'as short as it can be' => [true, 'alter table a add b int not null'];

        yield 'with every word' => [true, "ALTER TABLE IF EXISTS ONLY a\n    ADD COLUMN IF NOT EXISTS b INT NOT NULL"];

        yield 'on MariaDB, with a word before TABLE' => [true, 'ALTER ONLINE TABLE a ADD b INT NOT NULL'];

        yield 'the second change of several' => [true, 'ALTER TABLE a ALTER c SET DEFAULT 1, ADD b DECIMAL(10, 2) NOT NULL, ADD d INT DEFAULT 0'];

        yield 'in a block' => [true, 'DO $$ BEGIN IF true THEN ALTER TABLE a ADD b INT NOT NULL; END IF; SELECT 1 AS c; END $$'];

        yield 'with a default only in its comment' => [true, 'ALTER TABLE a ADD b INT NOT NULL /* DEFAULT 0 */'];

        yield 'with a check that has parentheses in it' => [true, 'ALTER TABLE a ADD b INT NOT NULL CHECK (b IN (1, 2) OR (b > (3 + 4)))'];

        yield 'one that takes NULL' => [false, 'ALTER TABLE a ADD b INT, ADD c INT NULL'];

        yield 'one with a default' => [false, "ALTER TABLE a ADD b VARCHAR(9) NOT NULL DEFAULT 'a, b'"];

        yield 'one that the server computes' => [false, 'ALTER TABLE a ADD b INT NOT NULL GENERATED ALWAYS AS (c + 1) STORED'];

        yield 'one that counts' => [false, 'ALTER TABLE a ADD b BIGSERIAL NOT NULL'];

        yield 'one that counts, by its other name' => [false, 'ALTER TABLE a ADD b SERIAL8 NOT NULL'];

        yield 'one that counts on MariaDB' => [false, 'ALTER TABLE a ADD b INT NOT NULL AUTO_INCREMENT'];

        yield 'a constraint on a column that is there' => [false, 'ALTER TABLE a ADD CONSTRAINT c NOT NULL b'];

        yield 'the same with no name' => [false, 'ALTER TABLE a ADD NOT NULL b'];

        yield 'a check that only says it' => [false, 'ALTER TABLE a ADD CHECK (b IS NOT NULL)'];

        yield 'a new table' => [false, 'CREATE TABLE a (b INT NOT NULL)'];

        yield 'an attribute of something else' => [false, 'ALTER DOMAIN a ADD CHECK (VALUE > 0) NOT NULL'];
    }

    private function lint(string $body): Lint
    {
        return new Lint(self::targets(), [$this->folder->migration($body)]);
    }

    /** @return list<Target> */
    private static function targets(): array
    {
        return [new Target(new MariaDbDialect('12.3')), new Target(new PostgresDialect('18'))];
    }
}
