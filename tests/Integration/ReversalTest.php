<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Integration;

use Generator;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Engine;
use Rak200\Migrations\ExitCode;
use Rak200\Migrations\History;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Reversal;
use Rak200\Migrations\Rule;

use function array_map;
use function implode;
use function in_array;
use function is_scalar;
use function preg_replace;

/**
 * That what `migrate` records to undo a migration does undo it, on both servers, when `down` runs it.
 *
 * @internal
 */
#[CoversNothing] // it proves what the recorded SQL does on the servers; which SQL that is, is the unit suite's
#[Group('database')]
final class ReversalTest extends CommandTestCase
{
    private const string ID = "Column::create('id', DataType::Int)->primaryKey()";

    private const string TEAMS = "yield Table::create('teams')->columns(" . self::ID . '); ';

    private const string USERS = "yield Table::create('users')->columns(" . self::ID . ", Column::create('email', DataType::VarChar)->length(100), Column::create('team_id', DataType::Int)); ";

    private const string KEY = "Ddl\\ForeignKey::create('users_team')->columns(['team_id'])->references('teams', ['id'])";

    /**
     * @param string $before the steps that make what is there before it
     * @param string $change the steps of the migration
     * @param bool   $erases whether to undo it can erase data
     */
    #[DataProvider('changes')]
    public function testAMigrationThatIsUndoneAndAppliedAgainLeavesTheSameSchema(Engine $engine, string $before, string $change, bool $erases): void
    {
        $person = $this->make($engine);
        $this->build('00_before', $before);
        $this->migrate();
        $start = $this->schema($person);
        $this->build('01_change', $change);
        $this->migrate();
        $changed = $this->schema($person);
        $this->assertNotSame($start, $changed);

        $this->assertSame($erases, $this->undo($person)->erases);

        $this->assertSame($start, $this->schema($person));
        $this->migrate();
        $this->assertSame($changed, $this->schema($person));
    }

    /** @return Generator<string, array{Engine, string, string, bool}> */
    public static function changes(): Generator
    {
        $email = static fn (int $length): string => "Column::create('email', DataType::VarChar)->length({$length})";

        $both = [
            'a table with all in it' => [self::TEAMS, "yield Table::create('posts')
                ->columns(" . self::ID . ", Column::create('team_id', DataType::Int), Column::create('slug', DataType::VarChar)->length(50)->comment('for the address'))
                ->index(Index::create('posts_slug')->columns(['slug']))
                ->constraints(Ddl\\ForeignKey::create('posts_team')->columns(['team_id'])->references('teams', ['id']), Ddl\\Check::create('posts_id')->condition('id > 0'))
                ->comment('posts');", true],
            'two tables, and a key from the last to the first' => ["yield Table::create('other')->column(" . self::ID . ');', self::TEAMS . self::USERS . "yield Table::alter('users')->index(Index::create('users_by_team')->columns(['team_id']))->constraint(" . self::KEY . ');', true],
            'a column, with its key and its index' => [self::TEAMS . self::USERS, "yield Table::alter('users')
                ->addColumn(Column::create('boss_id', DataType::Int)->comment('who'))
                ->index(Index::create('users_boss')->columns(['boss_id']))
                ->constraint(Ddl\\ForeignKey::create('users_boss_fk')->columns(['boss_id'])->references('teams', ['id']));", true],
            'indexes and constraints' => [self::USERS, "yield Index::create('users_team')->table('users')->columns(['team_id', 'email']);
                yield Table::alter('users')->constraints(Ddl\\UniqueKey::create('users_email')->columns(['email']), Ddl\\Check::create('users_id')->condition('id > 0'));", false],
            'an index that goes, and is given' => [self::USERS . "yield Index::create('users_email')->table('users')->columns(['email']);", "yield Table::alter('users')->dropIndex(Index::create('users_email')->columns(['email']));", false],
            'a wider column' => [self::USERS, "yield Table::alter('users')->modifyColumn({$email(200)}, {$email(100)});", true],
            'a column that takes NULL now, with a default and a comment' => [
                "yield Table::create('users')->columns(" . self::ID . ", {$email(100)}->nullable(false));",
                "yield Ddl\\Schema::diff(Table::create('users')->columns(" . self::ID . ", {$email(100)}->nullable(false)), Table::create('users')->columns(" . self::ID . ", {$email(100)}->default('x')->comment('y')));",
                false,
            ],
            'other names' => [self::USERS, "yield Table::alter('users')->renameColumn('email', 'address'); yield Table::alter('users')->renameTo('people');", false],
            'a view' => [self::USERS, "yield Ddl\\View::create('people')->query(Select::create()->select('id')->from('users'));", false],
            'a sequence' => [self::USERS, "yield Ddl\\Sequence::create('invoice')->startWith(100);", true],
        ];

        foreach (Engine::cases() as $engine) {
            foreach ($both as $name => $case) {
                yield "{$name}, on {$engine->name}" => [$engine, ...$case];
            }
        }

        yield 'the character set of a table, on MariaDB' => [Engine::MariaDB, self::USERS, "yield Table::alter('users')->charset('latin1', from: 'utf8mb4', fromCollation: 'utf8mb4_uca1400_ai_ci');", true];

        yield 'a schema with a table in it, on PostgreSQL' => [Engine::PostgreSQL, self::USERS, "yield Ddl\\Schema::create('shop'); yield Table::create('shop.items')->column(" . self::ID . ');', true];

        yield 'a type, with a column of it, on PostgreSQL' => [Engine::PostgreSQL, self::USERS, "yield Ddl\\EnumType::create('mood')->values(['ok', 'sad']); yield Table::alter('users')->addColumn(Column::create('mood', DataType::Enum)->enumType('mood'));", true];

        yield 'a key that is checked later, on PostgreSQL' => [Engine::PostgreSQL, self::TEAMS . self::USERS, "yield Table::alter('users')->constraint(" . self::KEY . "->notValid()); yield Table::alter('users')->validateConstraint('users_team');", false];
    }

    #[DataProvider('engines')]
    public function testSoDoesOneThatSaysHowByHand(Engine $engine): void
    {
        $person = $this->make($engine);
        $this->build('00_before', self::USERS);
        $this->migrate();
        $start = $this->schema($person);
        $this->build('01_change', <<<'PHP'
            yield new RawSql('CREATE VIEW names AS SELECT email FROM users', 'CREATE VIEW names AS SELECT email FROM users');
                    yield Insert::create()->into('users')->columns('id', 'email')->values(1, "it's");
            PHP, down: <<<'PHP'
            yield new RawSql(["DELETE FROM users WHERE email = 'it''s'", 'DROP VIEW names'], ["DELETE FROM users WHERE email = 'it''s'", 'DROP VIEW names']);
            PHP);
        $this->migrate();

        $reversal = $this->undo($person);

        $this->assertSame([true, $engine === Engine::PostgreSQL], [$reversal->erases, $reversal->inTransaction]);
        $this->assertSame([$start, [0]], [$this->schema($person), self::values($person, 'SELECT COUNT(*) FROM users')]);
        $this->migrate();
        $this->assertSame([1], self::values($person, 'SELECT COUNT(*) FROM names'));
    }

    /** Each of these builders gives what would drop it, or take it away. */
    #[DataProvider('engines')]
    public function testNothingUndoesWhatCanBeOlderThanTheMigration(Engine $engine): void
    {
        $person = $this->make($engine);
        $this->build('00_before', self::USERS . "yield Index::create('users_email')->table('users')->columns(['email']); yield Ddl\\Grant::create(Ddl\\Enum\\Privilege::Select)->on('users')->to('" . self::OTHER . "');");
        $this->build('01_table', "yield Table::create('users')->ifNotExists()->column(" . self::ID . ');');
        $this->build('02_index', "yield Index::create('users_email')->table('users')->columns(['email'])->ifNotExists();");
        $this->build('03_privilege', "yield Ddl\\Grant::create(Ddl\\Enum\\Privilege::Select)->on('users')->to('" . self::OTHER . "');");
        // Who has every right, since the user of the project may give none on MariaDB.
        $this->assertSame(ExitCode::Done, $this->type('migrate', user: null)[0]);

        $this->assertSame([null, null, null, null], self::values($person, "SELECT down_sql FROM {$this->history()} ORDER BY id"));
    }

    /** As the docs say. The index does no harm, and the next time it is not made again. */
    public function testMariaDbKeepsTheIndexThatItMadeForAForeignKey(): void
    {
        $person = $this->make(Engine::MariaDB);
        $this->build('00_before', self::TEAMS . self::USERS);
        $this->migrate();
        $start = $this->schema($person);
        $this->build('01_change', "yield Table::alter('users')->constraint(" . self::KEY . ');');
        $this->migrate();
        $changed = $this->schema($person);

        $this->undo($person);

        $this->assertSame($start, (string) preg_replace('~,\n  KEY `users_team` \(`team_id`\)~', '', $this->schema($person), 1, $count));
        $this->assertSame(1, $count);
        $this->migrate();
        $this->assertSame($changed, $this->schema($person));
    }

    /** As the docs say. It fails at its only statement, so nothing is lost, and the migration is still there. */
    public function testMariaDbDoesNotDropAnIndexThatAForeignKeyUses(): void
    {
        $person = $this->make(Engine::MariaDB);
        $this->build('00_before', self::TEAMS . self::USERS . "yield Table::alter('users')->constraint(" . self::KEY . ');');
        $this->build('01_change', "yield Index::create('users_by_team')->table('users')->columns(['team_id']);");
        $this->migrate();
        $changed = $this->schema($person);

        [$code, , $err] = $this->type('down', calls: self::DEVELOPMENT);

        $this->assertSame([ExitCode::Failed, $changed, ['before 1 up done 3/3', 'change 1 up done 1/1', 'change 1 down failed 0/1']], [$code, $this->schema($person), $this->attempts()]);
        $this->assertStringStartsWith("20260101000001_change, step 1 of what undoes it: It failed, and nothing was undone.\n\n  DROP INDEX `users_by_team` ON `users`\n\n", $err);
        $this->assertStringContainsString("applied  YYYY-MM-DD HH:MM UTC  20260101000001_change (undoing it failed, with the error 1553)\n", $this->type('status')[1]);
        $this->assertSame(ExitCode::Done, $this->type('status --check')[0]);
    }

    #[DataProvider('engines')]
    public function testADownWrittenLaterIsRecordedByResolve(Engine $engine): void
    {
        $person = $this->make($engine);
        $this->file('00_plans', 'CREATE TABLE plans (id INT)');
        $this->file('01_change', $view = 'CREATE VIEW ids AS SELECT id FROM plans');
        $this->migrate();
        $this->assertNull($this->reversal($person));
        $this->build('01_change', "yield new RawSql('{$view}', '{$view}');", down: "yield Ddl\\View::drop('ids');");

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nRecorded: what undoes 20260101000001_change. None of its SQL ran.\n", ''], $this->resolve('--applied=20260101000001'));
        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\nThe history says that already, so there is nothing to record.\n", ''], $this->resolve('--applied=20260101000001'));

        $this->assertSame(['plans 1 up done 1/1', 'change 1 up done 1/1', 'change 1 up done 0/1'], $this->attempts());
        $this->assertSame([ExitCode::Done, ExitCode::Done], [$this->type('status --check')[0], $this->type('migrate')[0]]);
        $this->assertFalse($this->undo($person)->erases);
        $this->assertSame([ExitCode::Done, ['ids']], [$this->type('migrate')[0], self::values($person, "SELECT table_name FROM information_schema.views WHERE table_name = 'ids'")]);
    }

    /** With the rule off, as some of these migrations rename a table. */
    private function migrate(): void
    {
        $this->assertSame([ExitCode::Done, ''], [($typed = $this->type('migrate', calls: '->turnOff(Rule::NoDrop)'))[0], $typed[2]]);
    }

    /** @return array{ExitCode, string, string} */
    private function resolve(string $typed): array
    {
        return $this->type("resolve {$typed}", calls: self::DEVELOPMENT);
    }

    /** Undoes the last migration, and gives what was recorded for that. */
    private function undo(PDO $person): Reversal
    {
        $reversal = $this->reversal($person) ?? self::fail('Nothing undoes it.');

        $this->assertSame([ExitCode::Done, "SERVER/migrations_app, test\n\n20260101000001_change\n  Undone in N s.\n\nUndone: 1.\n", ''], $this->type('down', calls: self::DEVELOPMENT));

        return $reversal;
    }

    /** What is recorded to undo the last migration. */
    private function reversal(PDO $person): ?Reversal
    {
        $policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
        $attempts = new History(new Database(new Connection($person, 'test'), $policy), $policy)->attempts();

        return $attempts === [] ? null : $attempts[array_key_last($attempts)]->recorded->reversal();
    }

    /** All that is in the database but the history, as text. */
    private function schema(PDO $person): string
    {
        if ($this->engine() === Engine::MariaDB) {
            return implode("\n", array_map(function (mixed $name) use ($person): string {
                [$kind] = self::values($person, "SELECT table_type FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '{$this->text($name)}'");
                $rows = $person->query('SHOW CREATE ' . (in_array($kind, ['VIEW', 'SEQUENCE'], true) ? $kind : 'TABLE') . " `{$this->text($name)}`");
                self::assertNotFalse($rows);

                return $this->text($rows->fetchColumn(1));
            }, self::values($person, "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations_history' ORDER BY 1")));
        }

        $ours = "n.nspname NOT LIKE 'pg\\_%' AND n.nspname NOT IN ('information_schema', 'migrations')";
        $lines = [];

        foreach ([
            "SELECT CONCAT_WS(' ', 'schema', n.nspname) FROM pg_namespace n WHERE {$ours} ORDER BY 1",
            "SELECT CONCAT_WS(' ', c.relkind, n.nspname, c.relname, obj_description(c.oid, 'pg_class')) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE {$ours} ORDER BY 1",
            // By their order, as a column that was dropped keeps its number.
            "SELECT CONCAT_WS(' ', n.nspname, c.relname, row_number() OVER (PARTITION BY c.oid ORDER BY a.attnum), a.attname, format_type(a.atttypid, a.atttypmod), a.attnotnull, a.attidentity, a.attgenerated, pg_get_expr(d.adbin, d.adrelid), col_description(c.oid, a.attnum)) FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum WHERE a.attnum > 0 AND NOT a.attisdropped AND c.relkind IN ('r', 'v') AND {$ours} ORDER BY 1",
            "SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE {$ours} ORDER BY 1",
            "SELECT CONCAT_WS(' ', o.conrelid::regclass, o.conname, pg_get_constraintdef(o.oid), o.convalidated) FROM pg_constraint o JOIN pg_namespace n ON n.oid = o.connamespace WHERE {$ours} ORDER BY 1",
            "SELECT CONCAT_WS(' ', c.relname, pg_get_viewdef(c.oid)) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind = 'v' AND {$ours} ORDER BY 1",
            "SELECT CONCAT_WS(' ', t.typname, string_agg(e.enumlabel, ',' ORDER BY e.enumsortorder)) FROM pg_type t JOIN pg_enum e ON e.enumtypid = t.oid GROUP BY t.typname ORDER BY 1",
        ] as $sql) {
            $lines = [...$lines, ...array_map($this->text(...), self::values($person, $sql))];
        }

        return implode("\n", $lines);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : self::fail('It is no text.');
    }
}
