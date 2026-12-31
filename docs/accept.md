# Accepting other SQL

A new release of rak200/sql-builder can write a migration that ran in another way. Nobody edited its file, and every database is as it should be, but [no run goes on](status.md#where-a-migration-stands) until the project says that both do the same. `accept` says it once, for every database. It writes a file that goes with the code, and changes no database.

After a `composer update`, it shows what there is to look at:

```
$ vendor/bin/migrations accept
db-1/app, local

/var/www/app/migrations/20261218101500_add_plan_to_users.php gives other SQL than what ran. It was not edited since, and rak200/sql-builder went from 0.21.0 to 0.22.0.

Where they differ, this ran:

ALTER TABLE `users` ADD COLUMN `plan_id` INT NULL;

Where they differ, it gives this now:

ALTER TABLE `users` ADD COLUMN `plan_id` INT;

To accept: 1. Warnings: 0. Errors: 0.

If the new SQL does the same to a database as what ran, this accepts it for every one:

  vendor/bin/migrations accept --all
```

With `--all`, or with the version of one migration, it accepts the new SQL:

```
Accepted: 1. Warnings: 0. Errors: 0.

This file says so, and goes with the code to every database:

  /var/www/app/migrations.accepted.json
```

Commit that file with the new `composer.lock`. Wherever the two are deployed, `migrate` goes on, in a pipeline with no terminal too.

## What to look at

A new database runs the new SQL, and the ones that there are have what ran. If the two do not do the same, the databases differ from then on, with no sign of it.

| The new SQL | What to do |
| --- | --- |
| does the same, such as when it leaves out what the server takes for granted | accept it |
| does something else | make the file give what ran, with a [`RawSql`](migrations.md#rawsql). That is no difference any more. If the project wants what the new SQL does, that goes in a new migration |
| is not there, since the new release cannot render the file | make the file give what ran, in the same way |

A table that is made with each of them tells for sure: compare what `SHOW CREATE TABLE`, or `\d` in `psql`, says of both.

`--all` takes every migration that ran with the SQL of another release of rak200/sql-builder. Where the release is the same as then, something else changed the SQL, such as `schemas` in the [policy file](policy.md#policy) or a class of the application. Undo that change. Or, where both do the same, accept that migration by its version.

## Where to type it

In an environment for [development](policy.md#policy), on a database that has the SQL that ran: one that `migrate` built before the update. One that was built after it has the new SQL, so nothing differs there, and a warning says so.

If only production has the SQL that ran, make another database that does:

1. With the code of before, and its `composer.lock`, run `migrate` on an empty database.
2. With the new `composer.lock`, type `accept` there.

A project that runs on both engines types it on a database of each, since each has SQL of its own. The file keeps both.

In production, `accept` only shows what differs, and exits 1 when something does. So a pipeline can ask there before a deploy, with the new code: `migrate` would refuse to run for the same reason.

## The file

It is `migrations.accepted.json`, beside the [policy file](policy.md) and named after it: with `config/database.php` it is `config/database.accepted.json`.

```json
{
    "format": 1,
    "accepted": [
        {
            "migration": "20261218101500_add_plan_to_users",
            "server": "mariadb",
            "ran": [
                "ALTER TABLE `users` ADD COLUMN `plan_id` INT NULL"
            ],
            "now": [
                "ALTER TABLE `users` ADD COLUMN `plan_id` INT"
            ],
            "checksums": {
                "ran": "fd1f0e…",
                "now": "2b6c1a…"
            }
        }
    ]
}
```

- **The SQL is there for who reviews the change.** The values that it binds are not, since the file is tracked and a migration can take one from elsewhere. Where both look the same, a value is what differs, and the command shows it.
- **The checksums are what counts.** They are of all the SQL of a migration, with its values. So one SQL is accepted in the place of another, and not a file: a comment that is edited later changes nothing, and an edit that gives other SQL stops a run, accepted before or not.
- **It goes on after another release.** What does the same as one of two does the same as the other. So a database that has the SQL of two releases ago needs nothing more.
- **It stays.** A database, or a backup, can have the SQL of then for years.
- **After a merge, it takes the entries of both sides.** While git's marks are in it, every command says so and does nothing.

## What stays as it is

- **The history of each database** has the SQL that ran there, and the release that wrote it. So a deploy can be taken back: the code of before gives the same SQL as the history has.
- **[`down`](down.md) runs what was recorded** when the migration was applied.
- **[`resolve --applied=`](resolve.md#other-uses)** still records another way to undo a migration, such as a `down()` that was written after its new SQL was accepted.

## When a file was edited too

A comment that was edited after its migration ran is [no difference](changes.md#recordedmigration), until a new release writes other SQL. From then on, nothing tells which of the two changed it, so `accept` takes no file that was edited. With nothing left to commit, bring back the files as they were when they ran, accept what they give, and make the edit again:

```
git checkout 1a2b3c4 -- migrations/
vendor/bin/migrations accept --all
git checkout HEAD -- migrations/
```

The new SQL is accepted then, so the edit changes nothing. With an edit that gives other SQL, that does not help: undo it, and write the change in a new migration.

## How it ends

| Exit code | When |
| --- | --- |
| 0 | nothing is left to accept. Either nothing was, or all that was typed is accepted |
| 1 | something is left: it was only shown, or it is nothing to accept, such as an edit. Or the command failed |
| 2 | something was typed wrong, such as a version that no migration has |

## `Acceptances`

The same, for a project with a console of its own. The [policy](policy.md#policy) has what is accepted, and a [`Status`](status.md#status) what differs:

```php
use Rak200\Migrations\Status;

$differences = [];

foreach (Status::of($database, $policy)->migrations as $migration) {
    if ($migration->error !== null && $migration->difference?->isAcceptable() === true) {
        $differences[] = $migration->difference; // to show to a person first
    }
}

$policy->accepted->with(...$differences)->write();
```

| Member | What it is |
| --- | --- |
| `$path` | the file. It is not there before something is accepted |
| `Acceptances::load(string $path)` | reads it. With no such file, nothing is accepted |
| `has(Difference $difference)` | whether the project accepts it |
| `isSame(string $checksum, string $other)` | whether two migrations do the same, by the checksums of their SQL: they are equal, or one is accepted in the place of the other |
| `with(Difference ...$differences)` | gives the same with these [differences](changes.md#difference) too. The file has none of them yet |
| `write()` | writes the file, with all that is accepted |

`with()` asks nobody, in production either. That is up to the project. It throws a `RefusedException` for a difference that nobody can accept: its file was edited, cannot be rendered, or does not give the same SQL twice, such as one with a random value. `load()` throws an `InvalidPolicyException` when the file cannot be read.
