# Undoing migrations

`down` undoes the last migration that was applied to a database. It runs [what was recorded for that](reversal.md) when the migration was applied, so the file can be edited since, or gone.

```
$ vendor/bin/migrations down
db-1/app, local

-- 20261218101500_add_plan_to_users: this undoes it, outside a transaction, and can erase data.
ALTER TABLE `users` DROP COLUMN `plan_id`;

To undo: 1.

Undo them in db-1/app, local? Type yes: yes

20261218101500_add_plan_to_users
  Undone in 0.1 s.

Undone: 1.
```

The migration is pending again after that, and the next `migrate` applies it, with what its file has by then. So one that is still being written can be undone, corrected and applied again.

## How far back it goes

| Option | What it undoes |
| --- | --- |
| none | the last migration that was applied |
| `--batch` | all that the last run applied, and that is there still |
| `--to=20261217090000` | all that was applied after that one, which stays |
| `--to=none` | every migration |

The last one that was applied goes first, whatever the versions say. A [late migration](migrate.md#a-late-migration) ran after some that have a later version, so it is undone before them, and then it is late again.

Where two modules have a migration of the version that `--to=` names, both stay.

With nothing to undo, it exits 0. So a `--to=` can be typed again, such as after a lost connection, and undoes nothing more. The two others would go further back.

## One that stopped halfway

Outside a transaction, the steps before the one that failed [stay](migrate.md#in-a-transaction-or-not), and no run starts after that. In an environment for development, `down` undoes these steps. Then the file can be corrected, and all of it runs again:

```
$ vendor/bin/migrations down
db-1/app, local

-- 20261218101500_add_plan_to_users stopped halfway: this undoes what is there of it, outside a transaction, and can erase data.
ALTER TABLE `users` DROP COLUMN `plan_id`;

To undo: 1.

Undo them in db-1/app, local? Type yes: yes

20261218101500_add_plan_to_users
  Undone in 0.1 s.

Undone: 1.
```

What undoes these steps is recorded when the migration stops, so its file can be corrected before `down` too. It ran last, so it is undone first, whatever the options are. `--to=` cannot name it, since it is not there whole.

`down` needs three things for that:

- **The statement that failed left nothing, and is the first of its step.** Some [can leave something](migrate.md#what-can-leave-something).
- **The builder of each step that ran says [what undoes it](reversal.md).** Raw SQL does not.
- **The migration has no [`down()`](reversal.md#reversiblemigration).** That is for all of it, and nothing says which part is for the steps that ran.

Any other is for a person to settle, with [`resolve`](resolve.md), such as one whose runner was killed. So is every one in production. Where the three are so, `resolve` shows there what undoes the steps that ran, and a person can run it by hand.

## Its other options

| Option | What it does |
| --- | --- |
| `--connection=` | says which connection of the [policy file](policy.md#policy). Without it, `default` |
| `--dry-run` | prints the SQL that would run, and whether it would run in a transaction. Nothing runs, and nothing is written |
| `--lock-timeout=` | how long a statement [waits for a lock](runs.md#waiting-for-a-lock) in this run, such as `10s`, or `none` |
| `-v` | shows what the driver says of [a failure to connect](connection.md#when-it-cannot-connect) |

## Who is asked

| Environment | At a terminal | With no terminal, as in a pipeline |
| --- | --- | --- |
| for development | a person is asked first | it goes ahead, so that CI can try what undoes a migration |
| production, which is [any other](policy.md#policy) | a person is asked first | it is refused |

`yes` undoes what is shown. With any other answer, or with none in 5 minutes, nothing is undone, and it exits 1.

While a person reads, another run can end. So once `down` has [the lock](runs.md#the-lock), it looks again. When it would undo something else than what was shown, nothing is undone, and it exits 1.

## In production

Two things more are asked of it there:

- **`--to=` says what stays.** Without it, `down` exits 2.
- **Nothing that [can erase data](reversal.md#what-can-erase-data) is undone**, unless the policy file turns [`Rule::NoDrop`](policy.md#rule) off there. Whether it can is what was recorded when the migration was applied.

An index or a constraint can go this way. For a table or a column, write a new migration that corrects what the last one did.

An environment is for development when the policy file says so, and nothing else is looked at. With [`Rule::RightDatabase`](policy.md#rule) off in it, as in CI, nothing notices a connection that reaches production by mistake. `down` then erases data there, and with no terminal it asks nobody.

## What is refused

`down` looks at all that it would undo before it undoes the first. When one of these is among them, nothing is undone, and the message has every reason:

- **One that [nothing undoes](reversal.md#when-nothing-undoes-it).** Write a [`down()`](reversal.md#reversiblemigration) in its file, and record it with [`resolve --applied=`](resolve.md#other-uses). Or undo it by hand, and record that with `resolve --rolled-back=`.
- **One that [`baseline`](baseline.md) recorded**, since the database is older than it.
- **One that can erase data**, in production.

It is refused too while any migration is stopped halfway, but for one that [it can undo](#one-that-stopped-halfway).

A file can have something else to undo its migration by now. What was recorded runs all the same, and a warning says so. `resolve --applied=` records what the file gives.

## When it fails

It stops at the first one that fails, and the ones that it undid before stay undone. The [same rules](migrate.md#in-a-transaction-or-not) as for `migrate` say what runs in a transaction, and what a failure leaves:

| The history says | What it means | What to do |
| --- | --- | --- |
| `failed` | nothing was undone, and the migration is there as it was | correct what the message says, and type it again |
| `stopped`, or `running` with no run going on | a part of it is undone, or can be. No run starts | [settle it](resolve.md#one-that-stopped-while-it-was-undone) |

When it is the recorded SQL that has to change, correct the `down()` in the file, and record it with `resolve --applied=`. One that had stopped halfway has no other SQL to record: undo the rest of it by hand, and say so with `resolve --rolled-back=`.

| Exit code | When |
| --- | --- |
| 0 | all of it is undone, or there is nothing to undo |
| 1 | it was refused, a migration failed, or [nobody said `yes`](#who-is-asked) |
| 2 | something was typed wrong, such as a version that is not applied. In production, also when there is no `--to=` |
| 4 | another run is going on, or a statement gave up [its wait for a lock](runs.md#waiting-for-a-lock) for the last time, and nothing of its migration was undone: try again later |

## Trying it in CI

What undoes a migration is seldom needed, and then it has to work. On an empty database, in an environment for development, a pipeline can try all of it:

```
vendor/bin/migrations migrate --connection=ci
vendor/bin/migrations down --connection=ci --to=none
vendor/bin/migrations migrate --connection=ci
```

The last one fails when a table was left behind. Where nothing undoes some of the migrations, `--to=` takes the version of the last of these, and the ones after it are tried.

## `Reverter`

The same, for a project with a console of its own, or for its tests:

```php
use Rak200\Migrations\Reach;
use Rak200\Migrations\Reverter;
use Rak200\Migrations\Version;

$reverter = new Reverter($database, $policy, static function (string $text): void { echo $text; });

$reversals = $reverter->plan();                              // what it would undo, in that order
$reversals = $reverter->undo();                              // the same, undone
$reversals = $reverter->undo(Reach::Last, $reversals);       // only when it is still that
$reversals = $reverter->undo(new Version('20261217090000')); // all that was applied after that one
```

How far back it goes is a [`Version`](migrations.md#version), or a `Reach`: `Reach::Last`, which it is without one, `Reach::Batch` or `Reach::All`.

It asks nobody, in production either. That is up to the project, which gives what a person saw to `undo()` after a yes. When it would undo something else by then, that throws a `ChangedPlanException`, and nothing was undone. What can erase data is refused in production here too.

| Argument | What it is |
| --- | --- |
| `Database $database`, `Policy $policy` | the [database](connection.md#database), and the policy that it was made with |
| `?Closure $say` | takes each text that it says while it runs |
| `?Closure $pause` | lets some seconds pass before a new try, in the place of `sleep()` |

Both methods give a list of `PlannedReversal`, with none when there is nothing to undo:

| Member of `PlannedReversal` | What it is |
| --- | --- |
| `$attempt` | the last [`Attempt`](history.md#attempt) of the migration, which says which one it is. Its `isBetweenSteps()` is true where only a part of it is there |
| `$reversal` | the [`Reversal`](reversal.md#reversal) that undoes it. Its `$inTransaction` is false where this server has [a table with no transactions](migrate.md#tables-with-no-transactions) in it |

And both throw:

| Exception | When |
| --- | --- |
| `BusyException` | another run is going on |
| `InvalidArgumentException` | no migration with that version is applied |
| `RefusedException` | [something is refused](#what-is-refused), and nothing was undone. The message has each reason |
| `HistoryException`, `InvalidRecordException` | the [history](history.md#what-is-refused) cannot be read |
| `PDOException` | the server refuses something before the first one is undone |

`undo()` throws a [`FailedMigrationException`](migrate.md#runner) too, when one fails.
