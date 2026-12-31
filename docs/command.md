# The command

`vendor/bin/migrations` takes a verb. Only the last eight use a database:

| Verb | What it does |
| --- | --- |
| [`make <name>`](#make) | writes a new migration, and prints its path |
| [`sql`](#sql) | prints the SQL of every migration, for one of the servers |
| [`lint`](#lint) | checks every migration for every server, and warns of what is risky |
| [`migrate`](#migrate) | applies the migrations that are pending |
| [`down`](#down) | undoes the last migration that was applied, or all that was applied after one |
| [`status`](#status) | says which migrations a database has, and which are pending |
| [`resolve`](#resolve) | shows what ran of a migration that stopped halfway, and records what a person says of it |
| [`baseline`](#baseline) | records which migrations a database has already, when it is older than them |
| [`accept`](#accept) | shows what a new release of rak200/sql-builder writes in another way, and accepts it for every database |
| [`watch`](#watch-and-cancel) | says what a run is doing on the server, until it ends |
| [`cancel`](#watch-and-cancel) | stops the run that is going on, and its statement on the server |

It reads the project's [policy file](policy.md): `migrations.php` in the current folder, or the one that `--config=` names. `--help` shows what each verb takes.

## `make`

```
vendor/bin/migrations make add_plan_to_users
```

- `AddPlanToUsers` and `"Add plan to users"` give the same name.
- In a project with modules, `--module=blog` says which one it is for. The folder of migrations is created when it is not there. The module's own folder has to be, or a name typed wrong would be a new module.
- The version is the time of now, in UTC. When the newest migration is dated later than that, it is one second after it, so a new migration is always the last to run.
- Its `up()` throws until the steps are written, so it cannot run before that.

## `sql`

```
vendor/bin/migrations sql --target=pgsql
```

`--target=` is `mariadb` or `pgsql`. It can be left out when the project has one server.

The SQL is for reading, with the values written in it. A run sends the values apart from it.

It can be saved to a file with `>`. What PHP says, and what a file of the project prints, goes with the errors.

When one of the migrations cannot run on that server, no SQL is printed. The command says why, and exits 1.

## `lint`

```
vendor/bin/migrations lint
```

It finds what [the plan refuses](plan.md#what-it-refuses) in every migration, on every server of the policy file, and exits 1 when there is something. What can run and is risky is a warning, and does not change the exit code:

| Warning | On | Why |
| --- | --- | --- |
| more than one statement [outside a transaction](migrate.md#in-a-transaction-or-not) | MariaDB, where a change to a table commits by itself, and both for a `NonTransactionalMigration` | when a statement fails, the ones before it stay, and the migration is half applied |
| rows written after a change to a table | PostgreSQL | the table stays locked until the migration ends, so the site waits for the rows too |
| a new column that takes no `NULL` and has no default, in a table that is there | both | during a deploy the previous version of the code is still running, and does not fill it |

The first two go away with one migration for each change, and one for the rows.

## `migrate`

```
vendor/bin/migrations migrate --connection=production
```

It applies what is pending, and stops at the first migration that fails. In [production](migrate.md#in-production), a person at a terminal is asked first. [What it does](migrate.md) has a page of its own: what it looks at before anything runs, what a failure leaves, and what to do then.

With `--dry-run`, it prints the SQL of what is pending, and runs nothing. Unlike [`sql`](#sql), that is only what the database does not have yet, written for its very version.

`--connection=` and `-v` are as in [`status`](#status), and [its other options](migrate.md#its-options) are for a wait and for a late migration.

## `down`

```
vendor/bin/migrations down
vendor/bin/migrations down --connection=production --to=20261217090000
```

It undoes the last migration that was applied, with what was recorded then. With `--batch` it undoes all that the last run applied, and with `--to=` all that was applied after a version, or everything with `--to=none`. A person at a terminal is asked first, and in [production](down.md#in-production) nothing that can erase data is undone. In an environment for development, it also undoes what ran of one that [stopped halfway](down.md#one-that-stopped-halfway). [What it refuses](down.md#what-is-refused), and what a failure leaves, is on a page of its own.

With `--dry-run`, it prints the SQL that would run, and runs nothing. `--connection=` and `-v` are as in [`status`](#status), and `--lock-timeout=` is as in `migrate`.

## `status`

```
vendor/bin/migrations status --connection=production
```

It says [where each migration stands](status.md#where-a-migration-stands) on a database, and what would stop a run. It writes nothing. With `--check`, [the exit code](status.md#in-a-pipeline) says it too, for a pipeline.

`--connection=` is one of the names of [`connect()`](policy.md#policy). Without it, it is `default`.

When it cannot connect, only the code of the failure shows. `-v` shows the rest of [what the driver says](connection.md#when-it-cannot-connect), which can name the user and the server.

## `resolve`

```
vendor/bin/migrations resolve --connection=production
vendor/bin/migrations resolve --connection=production --applied=20261218101500
```

Alone, it shows what ran of a migration that stopped halfway, what failed, what did not run, and what undoes the steps that ran, where that is known. With `--applied=` or `--rolled-back=`, it records that the database has a migration, or that it does not, and runs nothing. [Which one to say](resolve.md#which-one-to-say), and what else it is for, is on a page of its own.

`--connection=` and `-v` are as in [`status`](#status).

## `baseline`

```
vendor/bin/migrations baseline --connection=production --to=20261217090000
```

For a database whose tables are older than the migrations. It records that the database has each migration up to a version, or none of them with `--to=none`. It lists them first, and runs nothing. [Which version to say](baseline.md#which-version-to-say), and how a project starts on such a database, is on a page of its own.

`--to=` has to be there. `--connection=` and `-v` are as in [`status`](#status).

## `accept`

```
vendor/bin/migrations accept
vendor/bin/migrations accept --all
vendor/bin/migrations accept 20261218101500
```

After a new release of rak200/sql-builder, a migration that ran can give other SQL, and [no run goes on](changes.md) then. Alone, it shows each one. With `--all`, or with a version, it accepts the new SQL in the place of what ran, and says so in [a file](accept.md#the-file) that goes with the code to every database. It changes none of them. [What to look at](accept.md#what-to-look-at) first, and [which database](accept.md#where-to-type-it) to type it on, is on a page of its own.

With `--connection=` in production, it only shows them. That and `-v` are as in [`status`](#status).

## `watch` and `cancel`

```
vendor/bin/migrations watch --connection=production
vendor/bin/migrations cancel --connection=production
```

Both are for another terminal, while a run goes on: `watch` shows [what it waits for](runs.md#what-a-run-waits-for), and `cancel` [stops it](runs.md#stopping-a-run). With no run, they say so and exit 0.

`--connection=` and `-v` are as in [`status`](#status).

## How it ends

| Exit code | `ExitCode` | Meaning |
| --- | --- | --- |
| 0 | `ExitCode::Done` | done, or nothing to do |
| 1 | `ExitCode::Failed` | failed, or refused. `resolve` alone ends so when a migration stopped halfway, and `accept` when something is left to accept |
| 2 | `ExitCode::Usage` | typed wrong, such as an option that does not exist: nothing ran |
| 3 | `ExitCode::Pending` | migrations are pending, and nothing would stop a run. Only `status --check` ends so |
| 4 | `ExitCode::Busy` | another session is in the way, and nothing is half done: worth another try |

A failure never exits 0. A PHP warning in a file of the project counts as one, such as for a variable that does not exist, and so does a file that calls `exit`. What PHP only deprecates does not.

The script refuses to run from the web.

## From another console

What the verbs do is in classes, for a project that already has a console:

| Class | What it does |
| --- | --- |
| [`Folders::create()`](migrations.md#folders) | writes a new migration |
| [`Plan`](plan.md) | holds the statements that `sql` prints |
| [`Runner`](migrate.md#runner) | applies what is pending |
| [`Reverter`](down.md#reverter) | undoes what was applied |
| `Lint` | takes the targets, the migrations and the rules that are off, and gives `$errors` and `$warnings`, each a list of sentences |
| [`Status`](status.md#status) | compares the migrations with the history of a database |
| [`Resolver`](resolve.md#resolver) | records that a database has a migration, or that it does not, and [which ones an older database has](baseline.md#resolverbaseline) |
| [`Acceptances`](accept.md#acceptances) | says which SQL a project accepts in the place of what ran, and writes the file |
| `Console` | runs the whole command, with `run()` |

`run()` takes the arguments as `$argv` has them, and gives an `ExitCode`:

```php
use Rak200\Migrations\Console;

$console = new Console(
    out: static function (string $text): void { fwrite(STDOUT, $text); },
    err: static function (string $text): void { fwrite(STDERR, $text); },
    read: stream_isatty(STDIN) ? static fn (): string => (string) fgets(STDIN) : null,
    command: [PHP_BINARY, 'bin/app'],
);

exit($console->run(['bin/app', 'lint'])->value);
```

| Argument of `Console` | What it is |
| --- | --- |
| `Closure $out` | writes what a verb gives |
| `Closure $err` | writes what went wrong, and a question |
| `?Closure $read` | gives the line that a person types, or is null where there is no terminal. Then, in production, `migrate` [asks nobody](migrate.md#in-production), `down` [undoes nothing](down.md#who-is-asked), and `resolve` and `baseline` [record nothing](resolve.md#in-production) |
| `array $command` | what starts this same console in another process, so that `migrate` and `down` have [a `watch` beside them](runs.md#what-a-run-waits-for). A verb and its options go after it. Without it there is none |
| `?Closure $pause` | for a test, takes the place of `usleep()` |

The first argument of `run()` is the name of the program, which the messages repeat in the next command to type. An `InvalidCommandException` is what `Console` uses inside for something typed wrong, and never leaves it.
