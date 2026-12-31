# CLAUDE.md

Guidance for Claude Code when working in this repository.

@.rak200/CONVENTIONS.md
@vendor/rak200/coding-standard-php/CONVENTIONS.md

> If `.rak200/` is empty, the clone skipped its submodule:
> `git submodule update --init --recursive`. If the second import is missing, run
> `composer install` — PHP development needs it anyway.

## What this repository is

**rak200/migrations** is a PHP 8.4+ library that applies versioned changes to a database, written
with the builders of rak200/sql-builder, on MariaDB and PostgreSQL. So far its command writes, checks,
applies and undoes migrations, says which ones a database has, settles one that stopped halfway, starts
on a database that is older than its migrations, and accepts what a new release of sql-builder writes in
another way. What each class does is in [docs/](docs/README.md).

## Architecture

```
bin/migrations     # what a process needs around Console: the autoloader, the arguments, the outputs, the exit code
src/               # Migration, Version, and Folders, which finds each MigrationFile;
│                  # Plan, which renders them for a Target, with RawSql beside the builders, and
│                  # refuses what drops, renames or truncates (DropGuard); Reversal, what undoes one, from its
│                  # builders or from a ReversibleMigration, and whether that erases data (DataLoss);
│                  # RecordedMigration, what is recorded of one that runs, its Difference from what the file
│                  # gives later, and the Acceptances of a project, which is the other SQL that does the same;
│                  # Policy, which a project writes in its migrations.php, with each Rule; Connection, what
│                  # it knows of a database, and Database, which checks that it is the right one and sets it;
│                  # History, the table of what ran there (HistoryTable), with a row for each Attempt;
│                  # Status, which compares the files with it, with a MigrationStatus for each and its Standing;
│                  # Resolver, which records there what a person says of a migration, as a Resolution, or of a
│                  # database that is older than its migrations, as a Baseline;
│                  # Runner, which applies what is pending, and Reverter, which undoes what was applied, as
│                  # far back as its Reach, with a PlannedReversal for each; Execution, one attempt at either,
│                  # in a transaction unless it is of a NonTransactionalMigration or the server cannot undo it
│                  # (TransactionlessTables);
│                  # RunLock, which one run at a time has, and the Run that has it; Retries, which runs again
│                  # what gave up a lock, by the LockTimeout; RunWatch, what a run waits for, also in the
│                  # WatchProcess that `migrate` and `down` have beside them, and RunCancel, which stops it,
│                  # each from a session of its own;
│                  # Console, which reads what was typed and ends in an ExitCode; Lint, what is wrong or
│                  # risky in every migration
└── Exception/     # what the library throws
tests/
├── Unit/          # one class per unit, each naming what it covers
├── Integration/   # what a plan holds and what it refuses, what a connection is set for, what a history keeps,
│                  # what the recorded SQL undoes, and what a server erases or refuses to,
│                  # what `status` says of a database, what `migrate` and `down` leave when they fail, are
│                  # killed or lose their connection, when they ask, what they do after `resolve`,
│                  # `baseline` and `accept`, how a run is kept alone, waits and is stopped, and the `watch`
│                  # beside it, on MariaDB and PostgreSQL (group `database`), and the script in a process of
│                  # its own
└── Fixtures/      # a temporary folder, a connection to no server, the command in a process of its own, the
                   # processes of the system, a migration with every kind of step, and the statements that
                   # DropGuard refuses and lets through
docs/              # one page per unit, indexed by docs/README.md
```
