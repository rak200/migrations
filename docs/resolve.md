# Settling a migration

While a migration is [stopped halfway](migrate.md#in-a-transaction-or-not), no run starts, to apply or to undo anything, but for a `down` that [undoes what ran of it](down.md#one-that-stopped-halfway) in an environment for development. What is there of any other, only a person can tell. `resolve` shows what ran, and records what the person says: that the database has all of the migration, or nothing of it.

It runs none of the SQL, and looks at no table. So finish the migration by hand, or undo it, and only then say so.

```
$ vendor/bin/migrations resolve --connection=production
-- db-1/app, production

-- 20261218101500_add_plan_to_users stopped halfway: it failed with the error 1072.

-- This ran:
ALTER TABLE `users` ADD COLUMN `plan_id` INT NULL DEFAULT NULL;

-- This failed, and left nothing:
CREATE INDEX `users_plan` ON `users` (`plan`);

-- This did not run:
UPDATE users SET plan_id = 1;

-- This undoes what ran, and can erase data:
ALTER TABLE `users` DROP COLUMN `plan_id`;

When the database has all of it, such as after you finish it by hand:

  vendor/bin/migrations resolve --connection=production --applied=20261218101500

When it has nothing of it, such as after you undo it by hand:

  vendor/bin/migrations resolve --connection=production --rolled-back=20261218101500
```

The SQL is what the [history](history.md) recorded, so it is there when the file is gone. When the file gives other SQL by now, such as after a correction, that is shown too.

What undoes the steps that ran is there only where [`down` could run it](down.md#one-that-stopped-halfway) in an environment for development. Where it says `This failed, and can have left something`, look for that too, before anything is said.

## Which one to say

| | `--applied=` | `--rolled-back=` |
| --- | --- | --- |
| The database | has all of the migration | has nothing of it |
| By hand, before that | run what is missing | undo what ran |
| The next `migrate` | does not run it | runs all of it, from its first statement |
| Its SQL in the history, and [what undoes it](reversal.md) | what its file gives now, or what was recorded, when it has no file | what was recorded |

Correct the file first, when that is what failed. In the example the index is of a column that does not exist, so the file needs `plan_id` there, whichever of the two comes next.

Where both are as easy, undo it. The migration then runs whole, as it does on every other database.

What was recorded to undo the steps that ran is not for all of the migration. So with `--applied=` and no file, nothing undoes it later.

Each takes the version, or `blog/20261218101500` for the one of a module. Where the version is enough to tell which migration it is, the module can be left out.

### One that stopped while it was undone

A [`down`](down.md#when-it-fails) can stop halfway too. The SQL that is shown is then what undoes the migration, and the two ways out mean the same as above:

- **`--rolled-back=`** when the database has nothing of the migration, such as after you undo the rest by hand. The next `migrate` applies it again.
- **`--applied=`** when the database has all of it, such as after you make again by hand what went. The next `down` runs all that undoes it, from the first statement. That is what its file gives now, so correct its [`down()`](reversal.md#reversiblemigration) first, when that is what failed.

When only a part of the migration was there before that `down`, the first of the two takes less work.

## In production

In [production](migrate.md#in-production), only a person at a terminal can say it. The command shows the SQL again, asks, and records it after a `yes`. With any other answer, or with no terminal, as in a pipeline, nothing is recorded, and it exits 1.

In an environment for development nobody is asked.

While a person reads, another one can settle the same migration. So `resolve` takes [the lock](runs.md#the-lock) of a run and looks again. When it is not as it was shown, nothing is recorded.

## Other uses

The migration does not have to be a stopped one:

| What happened | What to say |
| --- | --- |
| Someone made an index by hand in production, and the migration for it came later | `--applied=` on that database. The others run it |
| A table came back from an older copy, without what a later migration did | `--rolled-back=` for each migration that is not there any more |
| A file has [another version, or is in another module](status.md#where-a-migration-stands), and what it does ran before that | `--applied=` for the new one, and only then `--rolled-back=` for the old one. In the other order, a run between the two would apply it again |
| A migration that ran has another way to undo it now, such as a [`down()`](reversal.md#reversiblemigration) that was written since | `--applied=`. It shows what is recorded and what the file gives, and then records that |

Both can leave a [late migration](migrate.md#a-late-migration):

- `--applied=` makes late the ones that are pending with an older version. So let `migrate` go first: it applies them, and stops at the one that is there already.
- One that is rolled back is late itself when a later one ran. `migrate` takes it when it is named.

## What is not recorded

- **What the history says already.** It exits 0, and asks nothing.
- **What undoes a migration that [`baseline`](baseline.md) recorded**, since its tables are older than it. That exits 0 too.
- **Anything, while a run goes on.** That includes a runner that was killed and left its statement on the server.
- **Anything, on a database that has tables and no history.** The history would then have that migration alone, and the others would look as if they never ran. [`baseline`](baseline.md) says it of all of them at once.
- **That a database with no table has a migration that makes one.**

## In the history

It is one more [row](history.md#what-it-holds), with `resolve` in its `flags`, and who said it. The row of what stopped stays as it was. In the output of [`status`](status.md), the line of the migration ends in `(recorded by resolve)`.

## How it ends

| Exit code | When |
| --- | --- |
| 0 | it is recorded, or the history said so already. Without an option: nothing stopped halfway |
| 1 | nothing was recorded, and the message says why. Without an option: a migration stopped halfway |
| 2 | something was typed wrong, such as a version that no migration has |
| 4 | a run is going on: try again when it ends |

## `Resolver`

The same, for a project with a console of its own:

```php
use Rak200\Migrations\Resolver;
use Rak200\Migrations\Version;

$resolver = new Resolver($database, $policy);

$resolution = $resolver->plan(new Version('20261218101500'), isApplied: true);

if ($resolution !== null) {
    $resolver->record($resolution);
}
```

`plan()` writes nothing, and gives null when the history says so already. Its third argument is the module, where more than one has that version. `record()` writes what `plan()` gave, and throws a `ChangedPlanException` when that is not how it is any more. A third method, `baseline()`, is for [a database older than its migrations](baseline.md#resolverbaseline).

It asks nobody, in production either. That is up to the project, which can show a person the `Resolution` first:

| Member of `Resolution` | What it is |
| --- | --- |
| `$migration` | its [`MigrationFile`](migrations.md#migrationfile), or its last [`Attempt`](history.md#attempt) when it has no file |
| `$attempt` | its last attempt, or null when there was none. How many statements of it ran is in `$done` |
| `$isApplied` | whether the database has the migration, as the person says |
| `$recorded` | the [SQL](changes.md#recordedmigration) that the history then has of it, and what undoes it |
| `isOnlyReversal()` | whether the history says already that the database has it, and only what undoes it is new |

| Argument of `Resolver` | What it is |
| --- | --- |
| `Database $database`, `Policy $policy` | the [database](connection.md#database), and the policy that it was made with |
| `?Closure $say` | takes the text that says that another session has a lock on the history |
| `?Closure $pause` | lets some seconds pass before a new try, in the place of `sleep()` |

They throw:

| Exception | When |
| --- | --- |
| `BusyException` | a run is going on |
| `InvalidArgumentException` | no migration has that version, or more than one does |
| `RefusedException` | it is one of the last two of [what is not recorded](#what-is-not-recorded) |
| `InvalidMigrationException` | its file cannot be rendered, or a folder or the name of a file is [not what it has to be](migrations.md#folders) |
| `HistoryException`, `InvalidRecordException` | the [history](history.md#what-is-refused) cannot be read, or made |
| `PDOException` | the server refuses something. Nothing was recorded then |

A [`Status`](status.md#status) gives the migrations that stopped, as the ones with `Standing::Stopped`.
