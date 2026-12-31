<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Composer\InstalledVersions;
use InvalidArgumentException;
use PDO;
use PDOException;
use Rak200\Migrations\Exception\HistoryException;
use Rak200\Migrations\Exception\InvalidRecordException;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Dt;
use Rak200\Utils\Exception\MalformedJsonException;
use Rak200\Utils\Iter;
use Rak200\Utils\Json;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;
use Throwable;
use ValueError;

use function getenv;
use function gethostname;
use function is_scalar;
use function version_compare;

/**
 * What ran on a database, in a table of that database: one row for each {@see Attempt}.
 *
 * A row changes while its attempt runs, and never after it ended.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class History
{
    private HistoryTable $table;

    /** The time of the server's clock, in UTC. In a transaction too, where PostgreSQL's `now()` stands still. */
    private string $now;

    /** It asks the server nothing yet. */
    public function __construct(
        private Database $database,
        private Policy $policy
    ) {
        $this->table = new HistoryTable($database, $policy);
        $this->now = match ($database->target->engine) {
            Engine::MariaDB => 'UTC_TIMESTAMP(6)',
            Engine::PostgreSQL => "clock_timestamp() AT TIME ZONE 'UTC'",
        };
    }

    /**
     * Makes the table, unless it is there. Only a command that writes calls it, and before a transaction,
     * which MariaDB would commit.
     *
     * @throws HistoryException when a newer release made it, it is a table of something else, or the server
     *                          refuses to make it, such as for a user who cannot make tables
     */
    public function create(): void
    {
        $this->table->create();
    }

    /**
     * The last attempt of each migration, in the order they were applied in: by run, and in each by
     * version and module. With no table there is none.
     *
     * @return list<Attempt>
     *
     * @throws HistoryException when a newer release made the table, it is a table of something else, a
     *                          row cannot be read, or the migrations it says were applied left nothing
     * @throws PDOException     when the server refuses, such as to a user with no right to the table
     */
    public function attempts(): array
    {
        if (!$this->table->exists()) {
            return [];
        }

        $attempts = $this->last($this->table);

        if ($this->table->isAlone() && Iter::any($attempts, static fn (Attempt $attempt): bool => $attempt->isApplied() && self::makesTable($attempt->recorded))) {
            throw new HistoryException(
                "The history {$this->table->name} says that migrations made tables, and the database {$this->database->name} has none. "
                . "They were removed, or the database was created again, and the history stayed. If it is meant to be empty, remove the history too:\n\n"
                . "  DROP TABLE {$this->table->name};"
            );
        }

        return $attempts;
    }

    /**
     * Why nothing says which of some migrations the database has, when this history has nothing. Null when
     * it is as it seems, and it has none.
     *
     * @internal
     *
     * @param list<MigrationFile> $files the migrations of the project
     *
     * @throws PDOException when the server refuses
     */
    public function doubt(array $files): ?string
    {
        if ($this->table->hasOlderTables()) {
            return 'The database has tables, and no history of what made them, so nothing says which of these migrations it has already. baseline records that: --to= takes the version of the last one that it has, or none.';
        }

        // With none, it is the first run of a project beside another, such as the same one in a schema for each client.
        if (!$this->table->hasTables()) {
            return null;
        }

        $files = Arr::keyBy($files, Printable::name(...));

        foreach ($this->table->others() as $other) {
            try {
                foreach ($this->last($other) as $attempt) {
                    $file = $files[Printable::name($attempt)] ?? null;

                    if ($file !== null && $attempt->isApplied() && $attempt->recorded->statements() !== [] && $attempt->recorded->isOf($file, $this->policy->accepted)) {
                        return "The history {$this->table->name} has nothing, and {$other->name}, in the same database, says that " . Printable::name($file)
                            . ' ran, with the same SQL. If that was the history of this project, its migrations would all run again. Say in the policy where it is, with history(), or move the table. If it was not, baseline records which ones ran here: --to= takes the version of the last one, or none.';
                    }
                }
            } catch (HistoryException|InvalidRecordException|PDOException) {
                // What cannot be read of another project's stops no run of this one.
                continue;
            }
        }

        return null;
    }

    /**
     * Whether one of some migrations makes a table and the database has none, so that it cannot have them all.
     * With one like that applied, {@see self::attempts()} would refuse the whole history.
     *
     * @internal
     *
     * @throws InvalidRecordException when what was recorded cannot be read
     * @throws PDOException           when the server refuses
     */
    public function lacksTablesOf(RecordedMigration ...$recorded): bool
    {
        return Iter::any($recorded, self::makesTable(...)) && $this->table->isAlone();
    }

    /** The number for a run that starts now, which is one more than that of the last. */
    public function nextBatch(): int
    {
        return (int) $this->database->run("SELECT COALESCE(MAX(batch), 0) + 1 FROM {$this->table->name}")->fetchColumn();
    }

    /**
     * Adds an attempt that starts now, and gives its number.
     *
     * In a transaction, it goes when what ran is undone. Outside one it stays, and a run that is cut
     * short leaves it running.
     *
     * @param Attempt|MigrationFile $migration the migration, or an earlier attempt when its file is gone
     * @param int                   $batch     the run it is part of
     * @param RecordedMigration     $recorded  what applies the migration, and what undoes it. To undo one, what
     *                                         was recorded when it was applied
     * @param list<string>          $flags     what else the run was given that changes what it may do. The
     *                                         rules that are off are there without it
     */
    public function start(Attempt|MigrationFile $migration, Direction $direction, int $batch, RecordedMigration $recorded, array $flags = []): int
    {
        $row = [
            'module' => $migration->module,
            'version' => $migration->version->value,
            'name' => $migration->name,
            'direction' => $direction->value,
            'state' => State::Running->value,
            'batch' => $batch,
            'checksum' => $recorded->checksum,
            'file_checksum' => $recorded->fileChecksum,
            'dialect' => $recorded->target->engine->value,
            'dialect_version' => $recorded->target->dialect->version,
            'sql' => $recorded->sql,
            'down_sql' => $recorded->downSql,
            'runner_version' => InstalledVersions::getPrettyVersion('rak200/migrations'),
            // The one that wrote the SQL, which can be older than the one that undoes it now.
            'sql_builder_version' => $recorded->release,
            'statements_total' => Arr::count($recorded->statements($direction)),
            'statements_done' => 0,
            // LOGNAME is there in a cron job too, where USER may not be.
            'os_user' => getenv('LOGNAME') ?: getenv('USERNAME') ?: null,
            'host' => gethostname() ?: null,
            'code_version' => $this->policy->codeVersion,
            'flags' => $this->flags($flags),
        ];

        $columns = Str::join(Arr::map(Arr::keys($row), $this->database->target->dialect->quoteSingleIdentifier(...)), ', ');
        $values = Str::join(Arr::map($row, static fn (): string => '?'), ', ');

        return (int) $this->database->run(
            "INSERT INTO {$this->table->name} ({$columns}, started_at, db_user) VALUES ({$values}, {$this->now}, CURRENT_USER) RETURNING id",
            ...Arr::values($row)
        )->fetchColumn();
    }

    /**
     * Says how many of its statements ran, each time that one more did.
     *
     * @param int $done how many, and more than the last time: MariaDB counts no row that stays the same
     *
     * @throws HistoryException when the attempt is not running
     */
    public function advance(int $attempt, int $done): void
    {
        $this->update($attempt, 'statements_done = ?', $done);
    }

    /**
     * Says of an attempt, just before it ends, that it stopped between two steps, and what undoes the ones that
     * ran. That takes the place of what undoes all of the migration.
     *
     * @internal
     *
     * @param list<string> $flags the ones that it was started with
     *
     * @throws HistoryException when the attempt is not running
     */
    public function betweenSteps(int $attempt, Reversal $reversal, array $flags = []): void
    {
        $this->update($attempt, 'down_sql = ?, flags = ?', RecordedSql::encodeReversal($reversal), $this->flags([...$flags, Attempt::BETWEEN_STEPS]));
    }

    /**
     * Ends an attempt: done, or failed when there is an error. Of the error it keeps the code alone, since
     * the message can have the values of a row in it.
     *
     * @param int  $done         how many of its statements ran
     * @param int  $milliseconds how long it took
     * @param bool $stopped      whether a part of what failed is there, or can be
     *
     * @throws HistoryException when the attempt is not running
     */
    public function finish(int $attempt, int $done, int $milliseconds, ?Throwable $error = null, bool $stopped = false): void
    {
        // MariaDB gives one SQLSTATE to a wait for a lock and to a column with no default, and a number to each.
        $code = $error instanceof PDOException
            ? $error->errorInfo[$this->database->target->engine === Engine::MariaDB ? 1 : 0] ?? null
            : null;

        $state = match (true) {
            $error === null => State::Done,
            $stopped => State::Stopped,
            default => State::Failed,
        };

        $this->update(
            $attempt,
            "state = ?, statements_done = ?, duration_ms = ?, error_code = ?, finished_at = {$this->now}",
            $state->value,
            $done,
            $milliseconds,
            is_scalar($code) ? (string) $code : null
        );
    }

    /**
     * The last attempt of each migration in one of the histories, in the order they were applied in.
     *
     * @return list<Attempt>
     *
     * @throws HistoryException when a row cannot be read
     */
    private function last(HistoryTable $table): array
    {
        [$started, $finished] = match ($this->database->target->engine) {
            Engine::MariaDB => ['h.started_at', 'h.finished_at'],
            // As text it would follow the server's DateStyle.
            Engine::PostgreSQL => ["to_char(h.started_at, 'YYYY-MM-DD HH24:MI:SS.US')", "to_char(h.finished_at, 'YYYY-MM-DD HH24:MI:SS.US')"],
        };

        /** @var list<array{id: int, module: ?string, version: string, name: string, direction: string, state: string, batch: int, checksum: string, file_checksum: string, dialect: string, dialect_version: string, sql: string, down_sql: ?string, sql_builder_version: ?string, statements_total: int, statements_done: int, error_code: ?string, started_at: string, finished_at: ?string, flags: string}> $rows */
        $rows = $this->database->run(
            "SELECT h.*, {$started} AS started_at, {$finished} AS finished_at FROM {$table->name} h WHERE h.id IN (SELECT MAX(id) FROM {$table->name} GROUP BY module, version)"
        )->fetchAll(PDO::FETCH_ASSOC);

        // Not by number: a row that says how an old attempt was settled is newer than the ones after it.
        return Arr::sortBy(
            Arr::map($rows, fn (array $row): Attempt => $this->read($row, $table)),
            static fn (Attempt $attempt): array => [$attempt->batch, "{$attempt->version}/{$attempt->module}"]
        );
    }

    /**
     * What else there is to know of an attempt, as text: the rules that are off, and what the run was given.
     *
     * @param list<string> $flags
     */
    private function flags(array $flags): string
    {
        return Json::encode([
            ...Arr::map($this->policy->off($this->database->environment), static fn (Rule $rule): string => "{$rule->name} off"),
            ...$flags,
        ]);
    }

    /** Changes the row of an attempt that is running, and no other. */
    private function update(int $attempt, string $changes, int|string|null ...$values): void
    {
        $changed = $this->database->run(
            "UPDATE {$this->table->name} SET {$changes} WHERE id = ? AND state = ?",
            ...[...$values, $attempt, State::Running->value]
        )->rowCount();

        // Something undid the row, or ended it, and what ran would be nowhere.
        if ($changed !== 1) {
            throw new HistoryException("The history {$this->table->name} has no attempt {$attempt} that is running, so how it went on is not recorded.");
        }
    }

    /** @param array{id: int, module: ?string, version: string, name: string, direction: string, state: string, batch: int, checksum: string, file_checksum: string, dialect: string, dialect_version: string, sql: string, down_sql: ?string, sql_builder_version: ?string, statements_total: int, statements_done: int, error_code: ?string, started_at: string, finished_at: ?string, flags: string} $row */
    private function read(array $row, HistoryTable $table): Attempt
    {
        $time = static fn (string $time) => Dt::parse("{$time} UTC", 'Y-m-d H:i:s.u e');

        try {
            /** @var list<string> $flags */
            $flags = (array) Json::decode($row['flags']);

            return new Attempt(
                $row['id'],
                $row['module'],
                new Version($row['version']),
                $row['name'],
                Direction::from($row['direction']),
                State::from($row['state']),
                $row['batch'],
                new RecordedMigration($this->target($row['dialect'], $row['dialect_version']), $row['checksum'], $row['file_checksum'], $row['sql'], $row['down_sql'], $row['sql_builder_version']),
                $row['statements_total'],
                $row['statements_done'],
                $row['error_code'],
                $time($row['started_at']),
                $row['finished_at'] === null ? null : $time($row['finished_at']),
                $flags
            );
        } catch (InvalidArgumentException|MalformedJsonException|ValueError $error) {
            // Someone wrote it by hand, and the message can have what they wrote.
            throw new HistoryException("Row {$row['id']} of the history {$table->name} cannot be read. " . Printable::text($error->getMessage()), previous: $error);
        }
    }

    /**
     * The server a migration ran on, at the version of then, or the oldest that sql-builder still takes.
     *
     * How MariaDB reads a schema and keeps a UUID is what the policy says now, and is not recorded. Where
     * the project changed it, a new database would differ from this one, and that has to show.
     */
    private function target(string $engine, string $version): Target
    {
        $since = static fn (string $oldest): string => version_compare($version, $oldest, '<') ? $oldest : $version;
        $ours = $this->database->target->dialect;
        $ours = $ours instanceof MariaDbDialect ? $ours : new MariaDbDialect();

        return new Target(match (Engine::from($engine)) {
            Engine::MariaDB => new MariaDbDialect($since(MariaDbDialect::MINIMUM_VERSION), $ours->schemas, $ours->uuids),
            Engine::PostgreSQL => new PostgresDialect($since(PostgresDialect::MINIMUM_VERSION)),
        });
    }

    /**
     * Whether a migration makes a table, which should be there once it is applied. One that only makes a
     * function, for example, says nothing of the tables.
     *
     * @throws InvalidRecordException when what was recorded cannot be read
     */
    private static function makesTable(RecordedMigration $recorded): bool
    {
        return Iter::any($recorded->statements(), static fn (PreparedStatement $statement): bool => Regex::matches(
            '~\bCREATE (?:OR REPLACE |UNLOGGED |FOREIGN )?TABLE\b~i',
            DropGuard::outline($statement->sql, $recorded->target->engine)
        ));
    }
}
