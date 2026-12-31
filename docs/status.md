# What a database has

`status` compares the migrations of a project with the [history](history.md) of a database: which ones ran, which are pending, and what would stop a run. Nothing runs, nothing is written, and a user who can only read is enough.

```
$ vendor/bin/migrations status --connection=production
db-1/app, production

applied  2026-12-16 14:41 UTC  20261216143000_create_plans
applied  2026-12-17 09:12 UTC  20261217090000_create_users
pending                        20261218101500_add_plan_to_users

Migrations: 3. Pending: 1. Warnings: 0. Errors: 0.
```

The time is when the last attempt began, to apply the migration or to [undo it](down.md).

## Where a migration stands

| | What it means | Does it stop a run? |
| --- | --- | --- |
| `applied` | it ran, and its file gives the same SQL, or one that the project [accepts in its place](accept.md). One that could not be undone, and changed nothing, is applied still. Its line says which of them it is | no |
| `pending` | it has not run, or it was undone. One that failed and left nothing is pending too. The line says which of them it is | only when [the plan refuses it](plan.md#what-it-refuses) |
| `late` | it is pending, and one with a later version ran before it, in any module | yes, unless [the run is told to take it](migrate.md#a-late-migration) |
| `renamed` | it is pending, and its SQL is that of one that ran and has no file any more, or one accepted in its place. Under another name it would run again | yes, until the file has its name back, or [the new one is recorded](resolve.md#other-uses) |
| `edited` | it ran, and its file was edited since and gives [other SQL](changes.md) | yes |
| `changed` | it ran, and gives other SQL now, though nobody edited its file | yes, until the project [accepts that](accept.md) |
| `missing` | it ran, and has no file. This code is older than the database, or the file is gone | no. It is a warning |
| `running` | a run is at it now, to apply it or to undo it | no |
| `stopped` | it stopped halfway, while it was applied or undone, and a part of it is there, or can be | yes, until someone [settles it](resolve.md), or `down` [undoes it](down.md#one-that-stopped-halfway) in an environment for development |

- **A run that is going on is known by its [lock](runs.md#the-lock).** When the lock is free, what the history still has as running was cut short, and is `stopped`. With [`Rule::OneRun`](policy.md#rule) off there is no lock, and the message says that a run can be at it still.
- **On PostgreSQL, a migration in a transaction is `pending` until it ends**, since nobody else sees its row before that. If its runner dies, the server undoes all of it, and it is pending again.
- **What `down` did is marked.** A line ends in `(undone)`, in `(undoing it)` while that goes on or when it stopped halfway, or in `(undoing it failed, with the error 1553)` when it changed nothing.
- **What a person said is marked too.** The line of a migration that [`resolve`](resolve.md) recorded ends in `(recorded by resolve)`, and of one that [`baseline`](baseline.md) did, in `(recorded by baseline)`.
- **So is other SQL that the project accepts.** The line of such a migration ends in `(other SQL now, accepted)`.

One more thing stops a run: **a database that has tables, and no history of what made them**, or one with no rows, when something is pending. The first migrations would make tables that are there already. [`baseline`](baseline.md) records which migrations the database has. These tables do not count:

- the tables of an extension of PostgreSQL, such as PostGIS;
- on MariaDB, the tables in other databases of the server;
- all of them, when another project has a history of its own in the database, since they can be of that one.

But when that other history has one of these migrations, with the same SQL, and there are tables where a new one would go, it can be the history of this very project, from before its policy [gave it another place](history.md#where-it-is). All of them would run again, so that stops a run too, until the policy says where that history is. If it is not of this project, `baseline` records which ones ran here. The same project in a schema for each client, on PostgreSQL, is no such case: the schema of a new client has no table yet.

## In a pipeline

`--check` says in its exit code what a run would find:

| Exit code | Meaning |
| --- | --- |
| 0 | nothing is pending, and nothing is wrong. One that is only `missing` is no failure |
| 1 | something would stop a run |
| 3 | migrations are pending |
| 4 | a run is going on, and this can change at any moment: worth another try |

While a run goes on and nothing that this code has is left to run, it is 0. Without `--check`, it exits 0 whatever it finds, and 1 only when it cannot read.

## `Status`

```php
use Rak200\Migrations\Status;

$status = Status::of($database, $policy); // the Database, and the Policy it was made with. Then the late ones that may run

foreach ($status->migrations as $migration) {
    echo "{$migration}\n"; // applied  2026-12-16 14:41 UTC  20261216143000_create_plans
}
```

| Member | What it is |
| --- | --- |
| `$migrations` | a `MigrationStatus` for each one that has a file or ran, by version and then by module |
| `$errors` | what would stop a run, a sentence or more for each |
| `$warnings` | what is not as it should be, and stops none |
| `$isBusy` | whether a run is going on |
| `pending()` | the [`MigrationFile`](migrations.md#migrationfile) of each one that has not run, in the order they would |
| `isDone()` | whether nothing that this code has is left to run, and nothing is wrong |

The constructor compares files and attempts that come from somewhere else, such as a test, and asks no server. `halfway()`, which says what is left of one that stopped, is internal, and can change in any release.

### `MigrationStatus`

| Member | What it is |
| --- | --- |
| `$standing` | where it stands, as a `Standing`: `Standing::Applied`, `Standing::Pending` and so on, one for each line of [the table](#where-a-migration-stands) |
| `$name` | which one it is, for people, such as `blog/20261216143000_create_plans` |
| `$file` | its [`MigrationFile`](migrations.md#migrationfile), or null when it has none |
| `$attempt` | its last [`Attempt`](history.md#attempt), or null when there was none |
| `$error` | why it would stop a run, or null |
| `$difference` | the [`Difference`](changes.md#difference) between what ran and what its file gives now, or null when they are the same. An applied one has it when the project accepts the new SQL |

`isPending()`, of a `Standing`, is true for `Pending`, `Late` and `Renamed`.
