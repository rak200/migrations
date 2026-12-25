# Roadmap

Pending work, ordered. Released history lives in `CHANGELOG.md`; a delivered entry is **removed** by the pull request that delivers it, not annotated as done.

## 0.1.0 — the core

With no database:

- #5 — find the migrations in their folders, in order
- #6 — render every step before the first one runs
- #7 — refuse a migration that drops, renames or truncates
- #8 — notice when an applied migration changes
- #9 — a policy file that says what a project allows and how to connect
- #10 — a command, with `make`, `sql` and `lint`

On MariaDB and PostgreSQL:

- #11 — prepare the connection, and refuse a database that is not the one expected
- #12 — a history of what ran, in the database it describes
- #13 — one run at a time, with waits an operator can see and stop
- #14 — `migrate` and `status`
- #15 — `resolve` and `baseline`
- #16 — `down`, with the SQL recorded when the migration was applied
- #17 — accept once a difference that comes from sql-builder alone

And then:

- #18 — a guide: first steps, safe changes and production

No release is cut before the last of them.

## After it

Each gets its issues when the release before it is out:

- **0.2** — retiring a column or a table as a step of its own, going on with a migration that stopped halfway, and `Ctrl+C`. The first release meant for production.
- **0.3** — copying data in batches, and concurrent indexes on PostgreSQL.
- **0.4** — letting a late migration pass when it touches nothing a newer one does, and SQLite.

## Later

- #19 — repeatable migrations, for views, triggers and functions
