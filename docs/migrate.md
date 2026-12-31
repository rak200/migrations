# Applying migrations

`migrate` applies what is pending on a database, in the order of the versions. It stops at the first migration that fails, and the ones before it stay.

```
$ vendor/bin/migrations migrate --connection=production
db-1/app, production

  20261217090000_create_plans, outside a transaction. Statements: 1.
  20261218101500_add_plan_to_users, outside a transaction. Statements: 1. Nothing undoes it.

Pending: 2. With --dry-run, it prints their SQL and runs nothing.

Apply them to db-1/app, production? Type yes: yes

20261217090000_create_plans
  Applied in 0.1 s.
20261218101500_add_plan_to_users
  ALTER TABLE users ADD COLUMN plan_id INT REFERENCES plans (id)
    1 s: waiting for a lock. Sessions with a transaction open, the oldest first: 58. Sessions that wait behind it: 0.
  Another session has a lock that it needs, so it gave up. It tries again in 1 s.
  Applied in 3.2 s.

Applied: 2.
```

`Nothing undoes it` says that [no way back](reversal.md) is recorded for a migration, such as one in raw SQL with no `down()`. It is applied all the same. A statement that takes more than a second has [what it waits for](runs.md#what-a-run-waits-for) under it. With nothing pending, `migrate` writes nothing, and exits 0.

## Its options

| Option | What it does |
| --- | --- |
| `--connection=` | says which connection of the [policy file](policy.md#policy). Without it, `default` |
| `--dry-run` | prints the SQL of what is pending, whether each migration runs in a transaction, and why nothing undoes it, when that is so. Nothing runs, and nothing is written |
| `--lock-timeout=` | how long a statement [waits for a lock](runs.md#waiting-for-a-lock) in this run, such as `10s`, or `none` |
| `--allow-out-of-order=` | the versions of the [late migrations](#a-late-migration) that may run, with a comma between two |
| `-v` | shows what the driver says of [a failure to connect](connection.md#when-it-cannot-connect) |

The SQL of `--dry-run` can be saved to a file with `>`. What is not SQL is a comment in it, and warnings go with the errors.

## In production

In production, a person at a terminal is asked first. Every environment is production, but for those that the [policy file](policy.md#policy) says are for development.

`yes` applies what is shown. With any other answer, or with none in 5 minutes, nothing runs, and it exits 1. No option answers in the place of a person.

Where there is no terminal, as in a pipeline, there is nobody to ask, and it goes ahead. Some deploys have a terminal with nobody at it. There, give it no input:

```
vendor/bin/migrations migrate --connection=production < /dev/null
```

While a person reads, another run can end, or a file can change. So once the run has the lock, what is pending is compared with what was shown. When it is something else, nothing runs, and it exits 1.

## Before anything runs

The run takes [the lock](runs.md#the-lock), and compares the database with the files, as [`status`](status.md) does. It also renders [every statement of every pending migration](plan.md). When something is wrong, nothing runs, and the message has every reason: a migration that was edited, renamed or left halfway, one that [a new release writes in another way](accept.md), a late one, a statement that the plan refuses, or [tables that no history tells of](baseline.md).

An applied migration that has no file any more is only a warning.

### A late migration

A migration is late when one with a later version ran before it, such as after two branches are merged. Another database ran them in another order, and the two can differ. So it is refused, and there are two ways out:

- **It ran on no database yet**: give its file a version of now, as [`make`](command.md#make) does.
- **It ran on another one, and can run after the later ones**: name its version, `--allow-out-of-order=20261218101500`. The [history](history.md#what-it-holds) records that. A version that is not late changes nothing.

## In a transaction, or not

What a failure leaves depends on whether the server can undo the migration:

| | In a transaction | Outside one |
| --- | --- | --- |
| Which migrations | on PostgreSQL, all but a [`NonTransactionalMigration`](#nontransactionalmigration). On MariaDB, those whose steps are all builders that read or write rows, in tables that have transactions | the others |
| Before it starts | nobody sees a row of the history | its row is there, `running`, and says after each statement how far it got |
| A statement fails | all of it is undone, and the migration is pending again | the first: the same, unless it [can have left something](#what-can-leave-something). A later one: the ones before it stay, and it is `stopped` |
| Nobody knows how it ended: the runner was killed, the connection was lost, or the history could not be written | the server undoes all of it. Only when the connection is lost as it ends can all of it be there, with its row | its row stays at `running`, and the next statement can have run too. It is `stopped` |

What is `stopped` keeps every later run from starting, until someone [settles it](resolve.md). In an environment for development, `down` [can undo the steps that ran](down.md#one-that-stopped-halfway), and the message says so. A statement that can have run is never run again by itself.

On MariaDB, a change to a table commits by itself. So write one change in each migration: then a failure leaves nothing.

### `NonTransactionalMigration`

PostgreSQL refuses some statements inside a transaction, such as `VACUUM`. A migration for one of them implements `NonTransactionalMigration` in the place of `Migration`:

```php
use Rak200\Migrations\NonTransactionalMigration;
use Rak200\Migrations\RawSql;
use Rak200\SqlBuilder\Dialect\Dialect;

return new class implements NonTransactionalMigration {
    public function up(Dialect $dialect): iterable
    {
        yield new RawSql(mariadb: [], pgsql: 'VACUUM (FULL) visits');
    }
};
```

It is best with one statement alone, since a failure undoes none of the ones before it.

### What can leave something

A first statement that fails, outside a transaction, leaves nothing. These can, and the migration is then `stopped`:

- a procedure or a block, which can commit a part of what it does;
- a list that MariaDB goes through one by one, such as `DROP VIEW a, b` or `GRANT … TO a, b`;
- `CREATE OR REPLACE TABLE`, which drops the table that is there first;
- on PostgreSQL, anything `CONCURRENTLY`, which leaves an index that is not valid;
- on MariaDB, rows written to a table with no transactions.

### Tables with no transactions

On MariaDB, the engines Aria, MyISAM and MEMORY have no transactions, among others. What a statement wrote to such a table stays, whatever fails later. So before each migration the run asks the server for them, and for the views, triggers and routines that lead to one. Where there is such a table, one whose body the server does not show to the user counts too. A migration with one of these names in its SQL runs outside a transaction. It can be the name of something else there, such as a column, and that does no harm.

The server shows a user only the tables that the user has a right to. When a trigger writes to another one, with no transactions, nothing tells before the migration runs. If it fails, the server says that rows stay, and the migration is `stopped`.

## What a migration finds set

[The settings of the connection](connection.md#what-is-set) are made again before each migration, and with them the database, or the `search_path`, where a name is looked for. Anything else that one sets stays for the later ones of the same run, such as the time zone. To set something for less than that, write `SET LOCAL` on PostgreSQL, which ends with the transaction, and `SET STATEMENT … FOR …` on MariaDB, which ends with the statement.

A transaction is the run's own, with the row of the history in it. So the plan [refuses](plan.md#what-it-refuses) raw SQL that opens or ends one. When a procedure leaves one open, what it did in it is undone, and the migration is `stopped`.

## When it fails

The message has the file, the step, the statement and what the server says of it. The statement has a `?` for each value that a builder binds. But what the server says can have a value of a row, such as `Duplicate entry 'ann@example.com' for key 'email'`, so mind who reads the log of a deploy. The history keeps the code of the error alone.

| Exit code | When | What to do |
| --- | --- | --- |
| 0 | everything is applied | |
| 1 | the run was refused, a migration failed, or [nobody said `yes`](#in-production) | what the message says |
| 2 | something was typed wrong, and nothing ran | |
| 4 | another run is going on, or a statement gave up [its wait for a lock](runs.md#waiting-for-a-lock) for the last time, and nothing of its migration is left | try again later |

## `Runner`

The same, for a project with a console of its own:

```php
use Rak200\Migrations\Runner;

$runner = new Runner($database, $policy, static function (string $text): void { echo $text; });

$plan = $runner->plan();         // the Plan of what is pending
$plan = $runner->migrate();      // the same, applied
$plan = $runner->migrate($plan); // only when it is still that one
```

It asks nobody. A project that shows the plan to a person first gives it to `migrate()` after a yes. When something else is pending by then, that throws a `ChangedPlanException`, and nothing ran.

| Argument | What it is |
| --- | --- |
| `Database $database`, `Policy $policy` | the [database](connection.md#database), and the policy that it was made with |
| `?Closure $say` | takes each text that it says while it runs |
| `array $late` | the [`Version`](migrations.md#version) of each late migration that may run |
| `?Closure $pause` | lets some seconds pass before a new try, in the place of `sleep()` |

Both throw:

| Exception | When |
| --- | --- |
| `BusyException` | another run is going on, and something is pending |
| `RefusedException` | something stops the run, and nothing ran. The message has each reason |
| `HistoryException`, `InvalidRecordException` | the [history](history.md#what-is-refused) cannot be read, or made |
| `InvalidMigrationException` | a folder or the name of a file is [not what it has to be](migrations.md#folders) |

And `migrate()` throws a `FailedMigrationException` when a migration fails. Its `$state` is what the history says of it: `State::Failed` when nothing of it is left, `State::Stopped` when something is, or can be, and `State::Running` when the history could not be written after it began. It is null when there may be no row of it: nothing ran, or the server undid all of it. Its `$isUndoable` is whether [`Reverter`](down.md#reverter) undoes [what is there of it](down.md#one-that-stopped-halfway). Its `$migration` is the [`MigrationFile`](migrations.md#migrationfile), or the last [`Attempt`](history.md#attempt) of one that was [being undone](down.md#reverter). The error itself is in `getPrevious()`.

Two classes are internal, and can change in any release: `Execution`, which applies or undoes one migration and writes its row of the history (`run()`), and `TransactionlessTables`, which asks for the tables with no transactions and what leads to them (`names()`), and looks for these names in some statements (`areIn()`).
