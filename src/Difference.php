<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Stringable;

/**
 * How the SQL of a migration that ran is not what its file gives now.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Difference implements Stringable
{
    /**
     * What ran, from the first statement that differs to the last.
     *
     * @var list<PreparedStatement>
     */
    public array $ran;

    /**
     * What the file gives now in its place.
     *
     * @var list<PreparedStatement>
     */
    public array $now;

    /**
     * Takes every statement, and keeps the ones from the first that differs to the last.
     *
     * @param list<PreparedStatement> $ran what ran
     * @param list<PreparedStatement> $now what the file gives now
     */
    public function __construct(
        /** The migration's file. */
        public MigrationFile $file,
        /**
         * Whether the file was edited after it ran. When it was not, the change came from outside it:
         * from a new release of rak200/sql-builder, the policy file, or something else it uses.
         */
        public bool $edited,
        array $ran,
        array $now,
        /** Why the file cannot be rendered now, or null when it can. */
        public ?InvalidMigrationException $error = null
    ) {
        $start = self::common($ran, $now);
        $ran = Arr::slice($ran, $start);
        $now = Arr::slice($now, $start);
        $end = self::common(Arr::reverse($ran), Arr::reverse($now));

        $this->ran = Arr::slice($ran, 0, Arr::count($ran) - $end);
        $this->now = Arr::slice($now, 0, Arr::count($now) - $end);
    }

    /**
     * How many statements are the same, from the first on.
     *
     * @param list<PreparedStatement> $a
     * @param list<PreparedStatement> $b
     */
    private static function common(array $a, array $b): int
    {
        $count = 0;

        while (isset($a[$count], $b[$count]) && RecordedSql::identify($a[$count]) === RecordedSql::identify($b[$count])) {
            ++$count;
        }

        return $count;
    }

    /** The difference, for people: the file, the cause, and the SQL of then and of now. */
    public function __toString(): string
    {
        $text = $this->file->path
            . ($this->error === null ? ' gives other SQL than what ran.' : ' ran, and cannot be rendered now.')
            . ($this->edited
                ? ' It was edited since.'
                : ' It was not edited since: a new release of rak200/sql-builder, the policy file, or something else it uses, changed that.');

        if ($this->error !== null) {
            $text .= "\n{$this->error->getMessage()}";
        }

        $ran = $this->error === null ? 'Where they differ, this ran:' : 'This ran:';

        foreach ([$ran => $this->ran, 'Where they differ, it gives this now:' => $this->now] as $title => $statements) {
            if ($statements !== []) {
                $text .= "\n\n{$title}\n";
            }

            foreach ($statements as $statement) {
                $text .= "\n" . Printable::text($statement->toDebugSql()) . ';';
            }
        }

        return $text;
    }
}
