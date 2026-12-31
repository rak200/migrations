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

    /** Whether another release of rak200/sql-builder wrote what ran, which can be all that changed it. */
    public bool $upgraded;

    /** Takes all that ran and all that the file gives now, and keeps the statements from the first that differs to the last. */
    public function __construct(
        /** The migration's file. */
        public MigrationFile $file,
        /**
         * Whether the file was edited after it ran. When it was not, the change came from outside it:
         * from a new release of rak200/sql-builder, the policy file, or something else it uses.
         */
        public bool $edited,
        /** What was recorded when it ran. */
        public RecordedMigration $recorded,
        /** What there is to record of it now, or null when its file cannot be rendered. */
        public ?RecordedMigration $rendered,
        /** Why the file cannot be rendered now, or null when it can. */
        public ?InvalidMigrationException $error = null
    ) {
        $this->upgraded = $recorded->release !== RecordedSql::release();
        $ran = $recorded->statements();
        $now = $rendered?->statements() ?? [];
        $start = self::common($ran, $now);
        $ran = Arr::slice($ran, $start);
        $now = Arr::slice($now, $start);
        $end = self::common(Arr::reverse($ran), Arr::reverse($now));

        $this->ran = Arr::slice($ran, 0, Arr::count($ran) - $end);
        $this->now = Arr::slice($now, 0, Arr::count($now) - $end);
    }

    /**
     * Whether a project can accept it, with {@see Acceptances::with()}: nobody edited the file since it ran, and
     * it gives some SQL.
     *
     * @phpstan-assert-if-true !null $this->rendered
     */
    public function isAcceptable(): bool
    {
        return !$this->edited && $this->rendered !== null;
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
        $release = RecordedSql::release();
        $text = $this->file->path
            . ($this->error === null ? ' gives other SQL than what ran.' : ' ran, and cannot be rendered now.')
            . ' It was ' . ($this->edited ? '' : 'not ') . 'edited since' . match (true) {
                $this->upgraded => ', and rak200/sql-builder went from ' . Printable::line($this->recorded->release ?? 'an unknown release') . " to {$release}.",
                $this->edited => '.',
                default => ", and rak200/sql-builder is still {$release}: the policy file, or something else that it uses, changed that.",
            };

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
