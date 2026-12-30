<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Policy;
use Rak200\Migrations\Rule;
use Rak200\Migrations\Tests\Fixtures\FakePdo;
use Rak200\Migrations\TransactionlessTables;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function str_starts_with;

/**
 * What it makes of the answers. That MariaDB says it of its tables is for the database group to prove.
 *
 * @internal
 */
#[CoversClass(TransactionlessTables::class)]
final class TransactionlessTablesTest extends TestCase
{
    private const string TABLES = 'SELECT t.table_name AS name';

    /** A view gives an empty body where the server does not show it, and the others null. */
    private const string WAYS = "SELECT table_name AS name, NULLIF(view_definition, '') AS body";

    public function testPostgreSqlHasNoneAndIsNotAsked(): void
    {
        $pdo = new FakePdo('pgsql', '18.7', ['SELECT CONCAT(' => '7412/app']);

        $this->assertSame([[], 0], self::names($pdo));
    }

    public function testMariaDbCanHaveNone(): void
    {
        $this->assertSame([[], 1], self::names(self::mariaDb([], [])));
    }

    public function testWhatLeadsToOneCountsToo(): void
    {
        $pdo = self::mariaDb(['logs', 'visits'], [
            // Each of these only after the next one is found.
            'orders' => 'BEGIN CALL note_it(NEW.id); END',
            'note_it' => 'INSERT INTO seen_logs VALUES (id)',
            'seen_logs' => 'select `app`.`Logs`.`id` AS `id` from `app`.`Logs`',
            'plans' => 'BEGIN INSERT INTO old_logs VALUES (1); END',
            'note_more' => 'BEGIN INSERT INTO logs_of_plans VALUES (1); END',
            'hidden' => null,
            'through_it' => 'CALL hidden()',
        ]);

        // One question for the tables and one for the rest, however long the way is.
        $this->assertSame([['logs', 'visits', 'seen_logs', 'hidden', 'note_it', 'through_it', 'orders'], 2], self::names($pdo));
    }

    /** @param list<string> $names */
    #[DataProvider('texts')]
    public function testItLooksForANameAsAWord(array $names, string $sql, bool $isThere): void
    {
        $this->assertSame($isThere, TransactionlessTables::areIn($names, self::statements($sql)));
    }

    /** @return iterable<string, array{list<string>, string, bool}> */
    public static function texts(): iterable
    {
        yield 'no name' => [[], 'SELECT 1', false];

        yield 'alone' => [['logs'], 'logs', true];

        yield 'quoted' => [['logs'], 'INSERT INTO `logs` (`id`) VALUES (?)', true];

        yield 'with its database' => [['logs'], 'DELETE FROM app.logs', true];

        yield 'in other letters' => [['logs'], 'DELETE FROM Logs', true];

        yield 'the second of two' => [['visits', 'logs'], 'DELETE FROM logs', true];

        yield 'neither of two' => [['visits', 'logs'], 'DELETE FROM users', false];

        yield 'the end of another' => [['logs'], 'DELETE FROM old_logs', false];

        yield 'the start of another' => [['logs'], 'DELETE FROM logs2', false];

        yield 'one that a pattern would read in its own way' => [['my.logs~'], 'DELETE FROM `my.logs~`', true];

        yield 'another that only fits it as a pattern' => [['my.logs'], 'DELETE FROM `my logs`', false];
    }

    public function testItLooksInEachStatement(): void
    {
        $statements = self::statements('SELECT * FROM plans', 'SELECT * FROM logs');

        foreach (['plans', 'logs'] as $name) {
            $this->assertTrue(TransactionlessTables::areIn([$name], $statements));
        }

        $this->assertFalse(TransactionlessTables::areIn(['logs'], []));
        // Two of them make no word together.
        $this->assertFalse(TransactionlessTables::areIn(['plansSELECT'], $statements));
    }

    /** @return list<PreparedStatement> */
    private static function statements(string ...$sql): array
    {
        return array_map(static fn (string $text): PreparedStatement => new PreparedStatement($text, []), array_values($sql));
    }

    /** @return array{list<string>, int} the names, and how many questions they took */
    private static function names(FakePdo $pdo): array
    {
        $database = new Database(new Connection($pdo, 'test'), Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase));
        $before = count($pdo->ran);
        $names = TransactionlessTables::names($database);
        $asked = array_slice($pdo->ran, $before);

        foreach ($asked as $number => [$sql]) {
            self::assertTrue(str_starts_with($sql, [self::TABLES, self::WAYS][$number] ?? 'nothing else'));
        }

        return [$names, count($asked)];
    }

    /**
     * @param list<string>           $tables
     * @param array<string, ?string> $ways   the body of each, by its name
     */
    private static function mariaDb(array $tables, array $ways): FakePdo
    {
        return new FakePdo('mysql', '12.3.4-MariaDB', [
            'SELECT CONCAT(' => 'db-1/app',
            self::TABLES => array_map(static fn (string $name): array => ['name' => $name], $tables),
            self::WAYS => array_map(static fn (string $name, ?string $body): array => ['name' => $name, 'body' => $body], array_keys($ways), $ways),
        ]);
    }
}
