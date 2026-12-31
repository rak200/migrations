# The history

What ran on a database is in a table of that database: which migrations, by which SQL, what undoes them, and how each attempt ended. [`migrate`](migrate.md) reads it to know what is left to run, [`down`](down.md) to know what to undo and how, and both write it. Nobody else has to.

## Where it is

| Engine | The table |
| --- | --- |
| MariaDB | `migrations_history`, in the application's database |
| PostgreSQL | `history`, in the schema `migrations` of the application's database |

There, a backup or a copy of the database takes its history along. A copy of the schema alone takes the table without its rows, and a history with no rows says nothing: [`baseline`](baseline.md#after-a-dump-is-loaded) then says what the copy has.

The first command that writes makes the table. One that only reads makes nothing.

`history()`, in the [policy file](policy.md#policy), changes the place:

- **For two projects in one database**, each with a history of its own, `history('blog')` puts another name where `migrations` is: `blog_history` on MariaDB, and the schema `blog` on PostgreSQL.
- **For a project whose migrations have a database user of their own**, `history(ownDatabase: true)` puts it in another database on MariaDB, named after the application's: `app_migrations` for `app`. The user of the site can then neither read nor change it. A backup has to cover both databases, and to restore both.

On PostgreSQL a schema is enough for that: a user has no right to one that another user made.

Choose it before the first migration runs. Changed later, the new place has nothing, and the first migrations would run again. A run that finds [another history of the database](status.md#where-a-migration-stands) with the same migrations is refused, and to move the table is up to you.

### What the user of the migrations needs

Besides the rights on the tables of the application:

| Where the history is | What it needs |
| --- | --- |
| MariaDB, in the application's database | `CREATE`, `SELECT`, `INSERT` and `UPDATE` there |
| MariaDB, in a database of its own | the same in that one, which the first command makes: ``GRANT CREATE, SELECT, INSERT, UPDATE ON `app\_migrations`.* TO migrator`` |
| PostgreSQL | `CREATE` on the database, or a schema that is there already: `CREATE SCHEMA migrations AUTHORIZATION migrator` |

A user with no right to read the history gets the error of the server, and not a history where nothing was applied.

## What it holds

One row for each attempt to apply a migration, or to undo it. What a person says of a migration, with [`resolve`](resolve.md) or [`baseline`](baseline.md), is a row too, in which nothing ran. A row changes while its attempt runs, and never after it ended. The last row of a migration is its state.

| Columns | What they say |
| --- | --- |
| `id` | the number of the attempt. A later one has a higher number |
| `module`, `version`, `name` | which migration |
| `direction` | `up` when it applies the migration, `down` when it undoes it. Where a person said it, `up` is that the database has it, and `down` that it does not |
| `state` | `running`, `done`, `failed`, when it left nothing, or `stopped`, when a part of it is there, or can be. One that is running with no run going on was cut short |
| `batch` | the run it was part of. A row of [`down`](down.md) has the one of the run that applied the migration. A row of [`resolve`](resolve.md) has the one of the attempt that it settles, or a new one when nothing was there of the migration. The rows of a [`baseline`](baseline.md) have a new one together |
| `checksum`, `file_checksum` | what tells whether the migration [changed since](changes.md) |
| `dialect`, `dialect_version` | the server, such as `mariadb` and `12.3.4` |
| `sql` | the statements that apply it, and their values, [as JSON](changes.md#what-is-recorded). On MariaDB the name goes between backticks in a query, since it is a reserved word |
| `down_sql` | [what undoes it](reversal.md#reversal), as JSON too, or `NULL` when nothing does. In a row that undoes it, both are as they were when it was applied. With `between steps` in its `flags`, it is what undoes the steps that ran, and those alone |
| `touched` | `NULL`, for a later release |
| `runner_version` | the release of this library that made the row |
| `sql_builder_version` | the release of rak200/sql-builder that wrote the SQL. In a row that undoes a migration, it is that of when it was applied |
| `statements_total`, `statements_done` | how many statements there are to run, which in a `down` are those that undo the migration, and how many of them ran |
| `error_code` | the error that ended it: MariaDB's number, such as `1205`, or PostgreSQL's SQLSTATE, such as `55P03` |
| `started_at`, `finished_at`, `duration_ms` | when, in UTC by the clock of the server, and for how long |
| `db_user`, `os_user`, `host` | the user of the database, the one of the system, and the machine |
| `code_version` | the version of the project's code, when the policy has a [`codeVersion()`](policy.md#policy) |
| `flags` | what the run was given that changes what it may do, as a JSON list: a rule that is off, such as `NoDrop off`, or a [late migration](migrate.md#a-late-migration) that it was told to take. Also `resolve` or `baseline`, for what [a person said](resolve.md) with one of the two, and `in a transaction`, for one that stopped in one: what ran of it was rolled back, but for rows in [a table with no transactions](migrate.md#tables-with-no-transactions). And `between steps`, for one that stopped between two of its steps, where [something undoes the ones that ran](down.md#one-that-stopped-halfway), and for each attempt to undo these |

The message of an error is not there, since it can have the values of a row in it. The values that a migration writes are, so customers' data and passwords do not belong in one.

On MariaDB, all the SQL of a migration goes in one packet, which `max_allowed_packet` limits to 16 MB unless the server says otherwise.

## `History`

```php
use Rak200\Migrations\History;

$history = new History($database, $policy); // the Database, and the Policy it was made with

foreach ($history->attempts() as $attempt) {
    echo "{$attempt->version} {$attempt->state->value}\n";
}
```

| Method | What it does |
| --- | --- |
| `attempts()` | gives the last attempt of each migration, in the order they were applied in. With no table there is none |
| `create()` | makes the table, unless it is there. On MariaDB that commits a transaction that is open |
| `nextBatch()` | gives the number for a new run, one more than that of the last |
| `start($migration, $direction, $batch, $recorded, $flags)` | adds an attempt that is running, and gives its number. The migration is a `MigrationFile`, or an earlier `Attempt` when the file is gone. What applies it, and what undoes it, is a [`RecordedMigration`](changes.md#recordedmigration). It adds the rules that are off to the flags |
| `advance($attempt, $done)` | says how many of its statements ran, each time that one more did |
| `finish($attempt, $done, $milliseconds, $error, $stopped)` | ends it: done, or failed when there is an error, of which it keeps the code alone. `$stopped` says that a part of what failed is there, or can be |

In a transaction, a row goes when what ran is undone. `advance()` and `finish()` refuse an attempt that is not running, with a `HistoryException`: something undid its row, or ended it, and what ran would be nowhere.

## `Attempt`

| Member | What it is |
| --- | --- |
| `$id`, `$module`, `$version`, `$name`, `$batch` | as in the table |
| `$direction` | `Direction::Up` or `Direction::Down` |
| `$state` | `State::Running`, `State::Done`, `State::Failed` or `State::Stopped` |
| `$recorded` | the [`RecordedMigration`](changes.md#recordedmigration): what applies it, what undoes it, and on which server |
| `$total`, `$done` | how many statements there are to run, and how many of them ran |
| `$errorCode` | the code of the error, or null |
| `$startedAt`, `$finishedAt` | when, in UTC. The second is null while it runs |
| `$flags` | as in the table |
| `isApplied()` | whether the database has the migration: it was applied, and not undone since |
| `isHalfway()` | whether a part of the migration can be there: a run is at it, or it stopped halfway |
| `isBetweenSteps()` | whether it is there as far as some of its steps, and `$recorded` has [what undoes these](down.md#one-that-stopped-halfway) |

## What is refused

Each of these is a `HistoryException`, and nothing runs:

- **A history that a newer release made.** The comment of the table has the version of its format: `rak200/migrations, format 1`.
- **A table with that name that is not a history.** `history()` takes another name. A dump made with `pg_dump --no-comments` loses the comment, and then the history is refused too, until the comment is back.
- **A row that cannot be read**, such as one that somebody wrote by hand.
- **A history that cannot be made**, such as by a user who cannot make tables. The message has what the server says.
- **A history that says migrations made tables, over a database that has none.** The database was created again, or its `public` schema was dropped, and the history stayed. Nothing would then be left to run, with every table missing. If the database is meant to be empty, the message has the line that removes the history, and the next run starts from the first migration.

What is shown of a history has its control characters written as their codes, such as `\u{1B}`: anyone who can write to the table could otherwise hide a line from the person who reads it in a terminal.

Two classes are internal, and can change in any release: `HistoryTable`, which makes the table (`create()`), says whether it is there (`exists()`), whether the database has no other (`isAlone()`), whether it has some that no history tells of (`hasOlderTables()`), whether some are where a new one would go (`hasTables()`), and which other histories it has (`others()`), and `Printable`, whose `text()`, `line()`, `name()` and `id()` write those codes. So are three methods of a `History`: `doubt()` and `lacksTablesOf()`, which say why nobody can tell what the database has when the history says nothing, and whether it has no table where a migration makes one, and `betweenSteps()`, which records what undoes the steps that ran. And so is `run()`, of a [`Database`](connection.md#database).
