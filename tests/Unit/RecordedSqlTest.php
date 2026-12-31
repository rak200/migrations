<?php

declare(strict_types=1);

namespace Rak200\Migrations\Tests\Unit;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\Migrations\RecordedSql;
use Rak200\Migrations\Reversal;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;

use function count;
use function hash;
use function ini_get;
use function ini_set;
use function var_export;

/**
 * The texts and the hashes are written out here, since the ones that databases hold cannot change.
 *
 * @internal
 */
#[CoversClass(RecordedSql::class)]
final class RecordedSqlTest extends TestCase
{
    public function testItWritesTheStepsAsJson(): void
    {
        $text = RecordedSql::encode([
            [new PreparedStatement('CREATE TABLE "a/ç" (id INT)'), new PreparedStatement("SELECT '\xff'")],
            [],
            [new PreparedStatement("INSERT INTO a\r\nVALUES (?, ?, ?, ?, ?, ?)", [1, 1.5, true, null, "é\r\n", "\x00\xff"])],
        ]);

        $this->assertSame(
            <<<'JSON'
                {"format":1,"steps":[[{"sql":"CREATE TABLE \"a/ç\" (id INT)","parameters":[]},{"sql":{"base64":"U0VMRUNUICf/Jw=="},"parameters":[]}],[],[{"sql":"INSERT INTO a\r\nVALUES (?, ?, ?, ?, ?, ?)","parameters":[1,{"float":"1.5"},true,null,"é\r\n",{"base64":"AP8="}]}]]}
                JSON,
            $text
        );
        $this->assertSame($text, RecordedSql::encode([
            RecordedSql::decode($text, self::target())[0],
            [],
            RecordedSql::decode($text, self::target())[2],
        ]));
    }

    public function testItWritesWhatUndoesThemInTheSameForm(): void
    {
        $reversal = new Reversal([[new PreparedStatement('DROP TABLE a')], []], true, false);
        $text = RecordedSql::encodeReversal($reversal);

        $this->assertSame('{"format":1,"transaction":true,"erases":false,"steps":[[{"sql":"DROP TABLE a","parameters":[]}],[]]}', $text);

        $read = RecordedSql::decodeReversal($text, self::target());

        $this->assertSame([true, false, null, 2, 'DROP TABLE a'], [$read->inTransaction, $read->erases, $read->reason, count($read->steps), $read->statements()[0]->sql]);
        $this->assertNull(RecordedSql::encodeReversal(new Reversal(reason: 'why')));
    }

    /** As in a row that someone wrote by hand. */
    public function testAReversalThatDoesNotSayItIsReadAsTheOneToTakeMoreCareWith(): void
    {
        $this->assertEquals(new Reversal([], false, true), RecordedSql::decodeReversal('{"format":1,"steps":[]}', self::target()));
    }

    #[DataProvider('values')]
    public function testAValueKeepsItsTypeAndEveryDigit(bool|float|int|string|null $value): void
    {
        $read = RecordedSql::decode(RecordedSql::encode([[new PreparedStatement('SELECT ?', [$value])]]), self::target());

        // As PHP writes them, since -0.0 is the same as 0.0, and NAN is not the same as itself.
        $this->assertSame(var_export([$value], true), var_export($read[0][0]->parameters, true));
    }

    /** @return iterable<string, array{null|bool|float|int|string}> */
    public static function values(): iterable
    {
        yield 'null' => [null];

        yield 'true' => [true];

        yield 'false' => [false];

        yield 'an int' => [\PHP_INT_MIN];

        yield 'a whole float' => [1.0];

        yield 'a float of many digits' => [0.1 + 0.2];

        yield 'a float that is small' => [5e-324];

        yield 'minus zero' => [-0.0];

        yield 'infinity' => [\INF];

        yield 'minus infinity' => [-\INF];

        yield 'no number' => [\NAN];

        yield 'digits' => ['1.0'];

        yield 'an empty string' => [''];

        yield 'line endings and a zero byte' => ["a\r\nb\rc\nd\0"];

        yield 'bytes' => ["\xff\xfe\r\n"];
    }

    public function testAFloatDoesNotDependOnPhpIni(): void
    {
        $statement = new PreparedStatement('SELECT ?', [0.1 + 0.2]);
        $settings = ['precision' => ini_get('precision'), 'serialize_precision' => ini_get('serialize_precision')];

        try {
            ini_set('precision', '5');
            ini_set('serialize_precision', '5');

            $this->assertStringContainsString('{"float":"0.30000000000000004"}', RecordedSql::encode([[$statement]]));
            $this->assertSame('["SELECT ?",{"float":"0.30000000000000004"}]', RecordedSql::identify($statement));
        } finally {
            foreach ($settings as $name => $value) {
                ini_set($name, (string) $value);
            }
        }
    }

    public function testWhatIsReadCanBeShown(): void
    {
        $text = RecordedSql::encode([[new PreparedStatement("UPDATE a SET b = ?, c = '?' WHERE d ?? ?", ["it's", 'x'])]]);

        $this->assertSame(
            "UPDATE a SET b = 'it''s', c = '?' WHERE d ? 'x'",
            RecordedSql::decode($text, self::target())[0][0]->toDebugSql()
        );
    }

    #[DataProvider('unreadable')]
    public function testItRefusesWhatItCannotRead(string $text, string $message): void
    {
        try {
            RecordedSql::decode($text, self::target());
            $this->fail('It was read.');
        } catch (InvalidRecordException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }

        $this->expectExceptionObject($error);

        RecordedSql::decodeReversal($text, self::target());
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadable(): iterable
    {
        yield 'a later form' => ['{"format":2,"steps":[]}', 'in a form that this release of rak200/migrations does not read'];

        yield 'no form' => ['{"steps":[]}', 'in a form that this release'];

        yield 'half of it' => ['{"format":1,"steps":[[{"sql":"SEL', 'The SQL recorded is not whole, or is not JSON.'];
    }

    public function testTheChecksumIsOfTheStatementsInOrder(): void
    {
        $insert = new PreparedStatement("INSERT INTO a\r\nVALUES (?, ?, ?)", [1, 0.1, "b\r\nc"]);
        $select = new PreparedStatement('SELECT 1');

        $checksum = hash('sha256', <<<'TEXT'
            ["INSERT INTO a\nVALUES (?, ?, ?)",1,{"float":"0.1"},"b\nc"]
            ["SELECT 1"]
            TEXT);

        $this->assertSame($checksum, RecordedSql::checksum([[$insert, $select]]));
        $this->assertSame($checksum, RecordedSql::checksum([[$insert], [], [$select]]));
        $this->assertNotSame($checksum, RecordedSql::checksum([[$select, $insert]]));
    }

    public function testItSaysWhichReleaseWritesIt(): void
    {
        $this->assertNotNull(RecordedSql::release());
        $this->assertSame(InstalledVersions::getPrettyVersion('rak200/sql-builder'), RecordedSql::release());
    }

    #[DataProvider('different')]
    public function testWhatIsNotTheSame(PreparedStatement $a, PreparedStatement $b): void
    {
        $this->assertNotSame(RecordedSql::identify($a), RecordedSql::identify($b));
    }

    /** @return iterable<string, array{PreparedStatement, PreparedStatement}> */
    public static function different(): iterable
    {
        $statement = static fn (bool|float|int|string|null $value): PreparedStatement => new PreparedStatement('SELECT ?', [$value]);

        yield 'an int and a float' => [$statement(1), $statement(1.0)];

        yield 'an int and its digits' => [$statement(1), $statement('1')];

        yield 'an int and a bool' => [$statement(1), $statement(true)];

        yield 'null and an empty string' => [$statement(null), $statement('')];

        yield 'bytes and the text they are recorded as' => [$statement("\xff"), $statement('/w==')];

        yield 'a space' => [new PreparedStatement('SELECT 1'), new PreparedStatement('SELECT  1')];
    }

    private static function target(): Target
    {
        return new Target(new PostgresDialect('18'));
    }
}
