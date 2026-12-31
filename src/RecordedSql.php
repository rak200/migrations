<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Composer\InstalledVersions;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Base64;
use Rak200\Utils\Exception\MalformedJsonException;
use Rak200\Utils\Hash;
use Rak200\Utils\Json;
use Rak200\Utils\Str;

use function is_array;
use function is_float;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * The SQL of a migration as text, to keep and to run again, and the hash that tells it from another.
 *
 * The text is JSON. What JSON would lose goes in an object with its name: a float, whose digits
 * depend on `php.ini`, as `{"float":"0.1"}`, and bytes that are not UTF-8, as `{"base64":"/w=="}`.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class RecordedSql
{
    /** The form of the text. A release that writes another has to go on reading this one. */
    private const int FORMAT = 1;

    private const int FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE;

    /**
     * Writes the steps as text, each with its statements, exactly as they run.
     *
     * @param list<list<PreparedStatement>> $steps
     * @param array<string, bool>           $more  what else there is to say of them, by its name in the text
     */
    public static function encode(array $steps, array $more = []): string
    {
        return Json::encode([
            'format' => self::FORMAT,
            ...$more,
            'steps' => Arr::map($steps, static fn (array $statements): array => Arr::map(
                $statements,
                static fn (PreparedStatement $statement): array => [
                    'sql' => self::write($statement->sql),
                    'parameters' => Arr::map(Arr::values($statement->parameters), self::write(...)),
                ]
            )),
        ], self::FLAGS);
    }

    /**
     * Reads the steps back, to run or to show.
     *
     * @return list<list<PreparedStatement>>
     *
     * @throws InvalidRecordException when the text is in no form this release reads
     */
    public static function decode(string $text, Target $target): array
    {
        return self::steps(self::record($text), $target);
    }

    /** Writes what undoes a migration, or gives null when nothing does. */
    public static function encodeReversal(Reversal $reversal): ?string
    {
        return $reversal->reason === null
            ? self::encode($reversal->steps, ['transaction' => $reversal->inTransaction, 'erases' => $reversal->erases])
            : null;
    }

    /**
     * Reads back what undoes a migration.
     *
     * @throws InvalidRecordException when the text is in no form this release reads
     */
    public static function decodeReversal(string $text, Target $target): Reversal
    {
        $record = self::record($text);

        // When someone wrote it by hand without them, the answer that does less.
        return new Reversal(self::steps($record, $target), $record['transaction'] ?? false, $record['erases'] ?? true);
    }

    /**
     * What makes a statement the same as another: its SQL and the values it binds, with their types.
     * Line endings do not count, since they come from how the file was checked out.
     */
    public static function identify(PreparedStatement $statement): string
    {
        return Json::encode(Arr::map(
            [$statement->sql, ...Arr::values($statement->parameters)],
            static fn (bool|float|int|string|null $value): array|bool|int|string|null => self::write(
                is_string($value) ? Str::replace($value, "\r\n", "\n") : $value
            )
        ), self::FLAGS);
    }

    /**
     * The SHA-256 of the statements in their order. The steps they are in do not count.
     *
     * It is recorded, so a change in what it is made of would make every migration that ran look changed.
     *
     * @param list<list<PreparedStatement>> $steps
     */
    public static function checksum(array $steps): string
    {
        return Hash::sha256(Str::join(
            Arr::flatMap($steps, static fn (array $statements): array => Arr::map($statements, self::identify(...))),
            "\n"
        ));
    }

    /** The release of rak200/sql-builder that is installed, which is what writes the SQL of a file now. */
    public static function release(): ?string
    {
        return InstalledVersions::getPrettyVersion('rak200/sql-builder');
    }

    /**
     * @return array{format: int, transaction?: bool, erases?: bool, steps: list<list<array{sql: array{base64: string}|string, parameters: list<null|array{base64: string}|array{float: string}|bool|int|string>}>>}
     *
     * @throws InvalidRecordException when the text is in no form this release reads
     */
    private static function record(string $text): array
    {
        try {
            /** @var array{format?: int, transaction?: bool, erases?: bool, steps: list<list<array{sql: array{base64: string}|string, parameters: list<null|array{base64: string}|array{float: string}|bool|int|string>}>>} $record */
            $record = Json::decode($text);
        } catch (MalformedJsonException $error) {
            throw new InvalidRecordException('The SQL recorded is not whole, or is not JSON.', previous: $error);
        }

        if (($record['format'] ?? null) !== self::FORMAT) {
            throw new InvalidRecordException(
                'The SQL was recorded in a form that this release of rak200/migrations does not read. A newer one may.'
            );
        }

        return $record;
    }

    /**
     * @param array{steps: list<list<array{sql: array{base64: string}|string, parameters: list<null|array{base64: string}|array{float: string}|bool|int|string>}>>, ...} $record
     *
     * @return list<list<PreparedStatement>>
     */
    private static function steps(array $record, Target $target): array
    {
        return Arr::map($record['steps'], static fn (array $statements): array => Arr::map(
            $statements,
            static function (array $statement) use ($target): PreparedStatement {
                $text = new PdoText(self::text($statement['sql']), $target->engine);

                return new PreparedStatement(
                    $text->sql,
                    Arr::map($statement['parameters'], self::read(...)),
                    dialect: $target->dialect,
                    offsets: $text->placeholders,
                    escapes: $text->escapes
                );
            }
        ));
    }

    /** @return null|array{base64: string}|array{float: string}|bool|int|string */
    private static function write(bool|float|int|string|null $value): array|bool|int|string|null
    {
        return match (true) {
            // The fewest digits that read back as the same float, whatever php.ini and the locale say.
            is_float($value) => ['float' => sprintf('%.*H', -1, $value)],
            is_string($value) && preg_match('//u', $value) !== 1 => ['base64' => Base64::encode($value)],
            default => $value,
        };
    }

    /** @param null|array{base64: string}|array{float: string}|bool|int|string $value */
    private static function read(array|bool|int|string|null $value): bool|float|int|string|null
    {
        return match (true) {
            !is_array($value) => $value,
            isset($value['float']) => match ($value['float']) {
                'INF' => \INF,
                '-INF' => -\INF,
                'NaN' => \NAN,
                default => (float) $value['float'],
            },
            default => self::text($value),
        };
    }

    /** @param array{base64: string}|string $text */
    private static function text(array|string $text): string
    {
        return is_string($text) ? $text : Base64::decode($text['base64']);
    }
}
