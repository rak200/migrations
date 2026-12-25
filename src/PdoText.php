<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Arr;
use Rak200\Utils\Regex;

use function preg_last_error_msg;
use function preg_match_all;

/**
 * The text of a statement as `PDO::prepare()` reads it, for what would only fail when it runs.
 *
 * It skips quoted text and comments as the driver of each engine does from PHP 8.4 on, and finds
 * the same placeholders, but for an apostrophe alone inside `$$ … $$`: it can keep the driver from
 * seeing where that text ends.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class PdoText
{
    /** What is no placeholder on MariaDB: quoted text, comments, `::`, and a `:name` glued to what is before it. */
    private const string MARIADB = <<<'REGEX'
        "[^"\\]*+(?:\\.[^"\\]*+)*+"|'[^'\\]*+(?:\\.[^'\\]*+)*+'|`[^`]*+`|/\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/|(?:--[ \t\x0B\f\r]|\#)[^\n]*+|::++|(?<=[a-zA-Z0-9]):\w++
        REGEX;

    /** The same on PostgreSQL, which has strings with escapes, `E'…'`, and between dollars, `$$ … $$`. */
    private const string POSTGRESQL = <<<'REGEX'
        [eE]'[^'\\]*+(?:(?:\\.|'')[^'\\]*+)*+'|'[^']*+'|"[^"]*+"|\$((?:[a-zA-Z_\x80-\xFF][\w\x80-\xFF]*+)?)\$[^$]*+(?:\$(?!\1\$)[^$]*+)*+\$\1\$|/\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/|--[^\n]*+|::++|(?<=[a-zA-Z0-9]):\w++
        REGEX;

    /**
     * Where PDO waits for a value, in bytes: at each `?`, and at each `:name`.
     *
     * @var list<int>
     */
    public array $placeholders;

    /**
     * Where each `??` is, in bytes, which PDO sends to PostgreSQL as its `?` operator.
     *
     * @var list<int>
     */
    public array $escapes;

    /**
     * Reads a text written for PDO.
     *
     * @throws InvalidMigrationException when PCRE cannot search it, as it is too long
     */
    public function __construct(
        /** The text. */
        public string $sql,
        Engine $engine
    ) {
        // MariaDB has no such operator, and its driver sends `??` as it is: two placeholders.
        $pattern = match ($engine) {
            Engine::MariaDB => self::outside(self::MARIADB, '\?|:\w++'),
            Engine::PostgreSQL => self::outside(self::POSTGRESQL, '\?\??|:\w++'),
        };

        // PCRE gives up on some texts of megabytes, and what it did not find would pass for nothing there.
        if (preg_match_all($pattern, $sql, $found, \PREG_OFFSET_CAPTURE) === false) {
            throw new InvalidMigrationException(
                'The statement cannot be searched for placeholders: ' . preg_last_error_msg() . '. A higher pcre.backtrack_limit may do.'
            );
        }

        [$escapes, $placeholders] = Arr::partition($found[0], static fn (array $at): bool => $at[0] === '??');

        $this->placeholders = Arr::map($placeholders, static fn (array $at): int => $at[1]);
        $this->escapes = Arr::map($escapes, static fn (array $at): int => $at[1]);
    }

    /**
     * The text of a builder that binds no value, which it writes as the engine reads it: there, a `?`
     * is PostgreSQL's operator, and is written `??` for PDO.
     */
    public static function fromBuilder(string $sql, Engine $engine): self
    {
        $text = new self($sql, $engine);

        return $engine === Engine::PostgreSQL
            ? new self(Regex::replace(self::outside(self::POSTGRESQL, '\?\??'), '??', $text->sql), $engine)
            : $text;
    }

    /** The pattern that finds something outside what a driver skips. */
    private static function outside(string $skipped, string $wanted): string
    {
        return "~(?:{$skipped})(*SKIP)(*FAIL)|{$wanted}~s";
    }
}
