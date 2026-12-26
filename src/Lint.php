<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Utils\Arr;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

/**
 * What can be told of a project's migrations with no database: the ones that a server would refuse, and
 * the ones that would run and are risky.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Lint
{
    /**
     * Why a migration cannot run, with its file, the step, and the servers it is about when it is not
     * about all of them.
     *
     * @var list<string>
     */
    public array $errors;

    /**
     * What is risky in one that can, said in the same way.
     *
     * @var list<string>
     */
    public array $warnings;

    /**
     * Renders every migration for every server.
     *
     * @param array<Target>       $targets the servers of the project
     * @param list<MigrationFile> $files   its migrations
     * @param list<Rule>          $off     the rules that are off in every environment
     */
    public function __construct(array $targets, array $files, array $off = [])
    {
        $errors = [];
        $warnings = [];

        foreach ($files as $file) {
            foreach ($targets as $target) {
                $engine = $target->engine->name;

                try {
                    $risks = self::risks(new Plan($target, [$file], $off)->migrations[0]);
                } catch (InvalidMigrationException $error) {
                    $errors[$error->getMessage()][$engine] = $engine;

                    continue;
                }

                foreach ($risks as $risk) {
                    $warnings["{$file->path}{$risk}"][$engine] = $engine;
                }
            }
        }

        $this->errors = self::once($errors, Arr::count($targets));
        $this->warnings = self::once($warnings, Arr::count($targets));
    }

    /**
     * Each message once, with the engines it is about, unless it is about every one.
     *
     * @param array<string, array<string, string>> $found the engines, by message
     *
     * @return list<string>
     */
    private static function once(array $found, int $targets): array
    {
        return Arr::values(Arr::map($found, static fn (array $engines, string $message): string => $message . (
            Arr::count($engines) === $targets ? '' : ' (on ' . Str::join($engines, ' and ') . ')'
        )));
    }

    /**
     * What is risky in a migration, to be said after the path of its file.
     *
     * @return list<string>
     */
    private static function risks(PlannedMigration $migration): array
    {
        $risks = [];
        $count = 0;
        $altered = false;

        foreach ($migration->steps as $index => $step) {
            $number = $index + 1;

            foreach ($step->statements as $statement) {
                $text = DropGuard::outline($statement->sql, $migration->target->engine);
                ++$count;

                if (self::addsRequiredColumn($text)) {
                    $risks[] = ", step {$number}: It adds a column that takes no NULL and has no default, and the code still running does not fill it. Let it take NULL, or give it a default.";
                }

                // Outside a transaction the lock ends with the ALTER TABLE.
                if ($altered && $migration->inTransaction && Regex::matches('~^ ?(?:INSERT|UPDATE|DELETE|MERGE|WITH)\b~i', $text)) {
                    $risks[] = ", step {$number}: It writes rows while a table altered before them is locked, and the site waits for both. Write them in a migration of their own.";
                    $altered = false;
                }

                $altered = $altered || Regex::matches('~^ ?ALTER TABLE\b~i', $text);
            }
        }

        if ($count > 1 && !$migration->inTransaction) {
            $risks[] = ": Its {$count} statements run outside a transaction, and when one fails the ones before it stay. Give each a migration of its own.";
        }

        return $risks;
    }

    /** Whether a statement adds, to a table that is there, a column that takes no `NULL` and has no default. */
    private static function addsRequiredColumn(string $outline): bool
    {
        if (!Regex::matches('~\bALTER (?:\w+ )*?TABLE\b~i', $outline)) {
            return false;
        }

        // With nothing between parentheses, each comma ends a change.
        $changes = Regex::split('~[,;]~', Regex::replace('~\((?:[^()]++|(?R))*+\)~', '', $outline));

        return Arr::findOrNull($changes, static fn (string $change): bool => Regex::matches('~\bADD (?!CONSTRAINT\b|NOT\b).*\bNOT NULL\b~i', $change)
            && !Regex::matches('~\b(?:DEFAULT|AS|AUTO_INCREMENT|\w*SERIAL\d?)\b~i', $change)) !== null;
    }
}
