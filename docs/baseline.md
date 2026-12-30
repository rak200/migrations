# A database older than its migrations

The tables of a database can be older than the migrations of its project: another tool made them, or a dump, or somebody by hand. `migrate` refuses such a database while its [history](history.md) says nothing, since the first migrations would make what is there already. `baseline` records which of the migrations it has, and from then on `migrate` applies the others.

It runs none of the SQL, and looks at no table. So make sure of it first, and only then say so.

```
$ vendor/bin/migrations baseline --connection=production --to=20261217090000
db-1/app, production

The database has these, and no run applies them:

  20261216143000_create_plans
  20261217090000_create_users

The database does not have these, and the next run applies them:

  20261218101500_add_plan_to_users

Record that db-1/app, production, has 2 of 3 migrations? Type yes: yes

Recorded: the database has 2 of 3 migrations. None of their SQL ran.
```

## Which version to say

`--to=` takes the version of the last migration that the database has. It says that the database has every one up to that, in any module, and none of the later ones.

| The database | What to say |
| --- | --- |
| has what all the migrations up to one do | the version of that one |
| has only tables that no migration makes | `none`. Every migration is pending then |
| has some of the later ones too | the last version up to which it has them all, or `none`. Then `resolve --applied=` [for each one of the others](resolve.md#other-uses) |

It has to be typed, since only a person knows it. A version that no file has is refused: it can be one typed wrong, and later than all of them.

To be sure, run `migrate` on an empty database, and compare its schema with that of this one. `mariadb-dump --no-data` and `pg_dump --schema-only` give both as text.

## Where the first tables come from

A new database, such as the one of a test, needs the tables that are older than the migrations too. There are two ways:

- **A migration makes them.** The first one creates every table as it is now. A new database runs it, and on those that have the tables `baseline --to=` takes its version.
- **Something else makes them**, such as a dump that is loaded before the first run. Then no migration makes them, and each database takes a `baseline --to=none` after that.

With the first, `migrate` alone makes a whole database.

### After a dump is loaded

A dump has the history of its database too, and with its rows there is nothing more to say. In a dump of the schema alone the history has no rows, and says nothing. The same goes for a dump without it, such as where it is [in a database of its own](history.md#where-it-is). So say which version the dump was made at:

```
mariadb app < schema.sql
vendor/bin/migrations baseline --connection=ci --to=20261217090000
vendor/bin/migrations migrate --connection=ci
```

## In production

In [production](migrate.md#in-production), only a person at a terminal can say it. The command lists the migrations, asks, and records it after a `yes`. With any other answer, or with no terminal, as in a pipeline, nothing is recorded, and it exits 1.

In an environment for development nobody is asked.

While a person reads, another one can record something, or a file can change. So `baseline` takes [the lock](runs.md#the-lock) of a run and looks again. When it is not as it was shown, nothing is recorded.

## What is not recorded

- **What the history says already.** It exits 0, and asks nothing.
- **Anything, while a run goes on.**
- **Anything, when the history says that the database has a migration.** From there on, [`resolve`](resolve.md) takes them one by one.
- **Anything, while a migration is stopped halfway.** `resolve` settles it first.
- **That a database with no table has migrations that make one.**

## In the history

Each migration that the database has gets a [row](history.md#what-it-holds), with `baseline` in its `flags`, and who said it. All of them are there, or none. With `--to=none`, each migration gets one that says that the database does not have it, since a history with no rows says nothing. In the output of [`status`](status.md), their lines end in `(recorded by baseline)`.

A row has the SQL that the file gives now. So the file has to stay as it is, as that of [any migration that ran](changes.md). [What would undo it](reversal.md) is not recorded, since that would remove tables that are older than the migrations. So [`down`](down.md#what-is-refused) goes back as far as these, and no further.

## How it ends

| Exit code | When |
| --- | --- |
| 0 | it is recorded, or the history said so already |
| 1 | nothing was recorded, and the message says why |
| 2 | something was typed wrong: there is no `--to=`, or no file has that version |
| 4 | a run is going on: try again when it ends |

## `Resolver::baseline()`

The same, for a project with a console of its own, with the [`Resolver`](resolve.md#resolver) that `resolve` uses:

```php
use Rak200\Migrations\Resolver;
use Rak200\Migrations\Version;

$resolver = new Resolver($database, $policy);

$baseline = $resolver->baseline(new Version('20261217090000')); // or null, for a database that has none

if ($baseline !== null) {
    $resolver->record($baseline);
}
```

`baseline()` writes nothing, and gives null when the history says so already. `record()` writes what it gave, and asks nobody, in production either. That is up to the project, which can show a person the `Baseline` first:

| Member of `Baseline` | What it is |
| --- | --- |
| `$to` | the version that was given, or null |
| `$resolutions` | a [`Resolution`](resolve.md#resolver) for each row that the history gets. In all of them `$isApplied` is true, or in all of them false when the database has none |
| `$pending` | the [`MigrationFile`](migrations.md#migrationfile) of each migration that the database does not have |

Both throw [what `plan()` throws](resolve.md#resolver). Here a `RefusedException` is one of the last three of [what is not recorded](#what-is-not-recorded), and an `InvalidArgumentException` says that no file has the version, or that there is none at all.
