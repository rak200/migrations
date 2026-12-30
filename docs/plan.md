# The plan

MariaDB cannot undo a change to a table. So every statement of every migration is written before the first one runs, and one that cannot be written for the server stops the run with nothing applied.

## `Plan`

A `Plan` takes a target and the migrations, and holds what is going to run. It runs nothing, and needs no connection:

```php
use Rak200\Migrations\Plan;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Dialect\Dialect;

$target = new Target(Dialect::fromPdo($pdo));
$plan = new Plan($target, $folders->migrations());

foreach ($plan->migrations as $migration) {
    $migration->file;          // the MigrationFile
    $migration->inTransaction; // whether a failure undoes all of it
    $migration->statements();  // the statements of all its steps
    $migration->reversal();    // what undoes it, as a Reversal

    foreach ($migration->steps as $step) {
        $step->source; // the builder or the RawSql, as the migration gave it

        foreach ($step->statements as $statement) {
            $statement->sql;          // the text for PDO::prepare()
            $statement->parameters;   // the values to bind to it
            $statement->toDebugSql(); // the two together, to read
        }
    }
}
```

`$folders` is a [`Folders`](migrations.md#folders). A third argument, `$off`, takes the rules that the [policy file](policy.md#rule) turns off. A fourth, `$transactionless`, takes the names of the [tables with no transactions](migrate.md#tables-with-no-transactions) on the server, which decide on MariaDB what [runs in a transaction](migrate.md#in-a-transaction-or-not).

[What undoes a migration](reversal.md) is a part of the plan, since it is recorded when the migration runs.

A run makes its own plan, of what is pending. [`Runner::plan()`](migrate.md#runner) gives it.

The parts of a plan are a `PlannedMigration` for each file, a `PlannedStep` for each step, and sql-builder's `PreparedStatement` for each statement. A step can have several: PostgreSQL creates a table and its index in two.

## What it refuses

An `InvalidMigrationException` names the file and the step, counted from 1, and nothing else of the plan is kept:

| Refused | What to do |
| --- | --- |
| something the builder cannot write for that server | what its message says |
| raw SQL with nothing for that engine | give its SQL, or `[]` |
| a `?` or a `:name` that no value goes with, which PDO would wait for | bind it with a builder, or write `??` for PostgreSQL's `?` operator |
| `Expr::param()` with no value, which would write `NULL` | give the value, or `null` itself |
| `concurrently()` on PostgreSQL, for now: when it fails, an invalid index stays behind | build the index without it |
| raw SQL that opens or ends a transaction, such as `COMMIT` or MariaDB's `SET autocommit`: the run does that, [with its history](migrate.md#what-a-migration-finds-set) | leave it out. A `SAVEPOINT` passes |
| `LOCK TABLES` on MariaDB, after which the session can use no other table, the history included | leave it out |
| anything that is not a step, such as a string | use a builder or a `RawSql` |

The same goes for the steps of a [`down()`](reversal.md#reversiblemigration). The message then says `step 1 of down()`.

It refuses to drop, rename or truncate too, as the next section says. It looks for no other mistake in raw SQL: the server finds those when it runs.

## Nothing is dropped

A dropped column does not come back, and a renamed one breaks the code still running while the new version is deployed. What is no longer used stays, with its data, and a migration takes only its keys, indexes, triggers and `NOT NULL` away. So the plan refuses these, from a builder and in raw SQL:

| Refused | What to write instead |
| --- | --- |
| dropping a column | let it take `NULL`, and drop only the keys, indexes and constraints on it |
| dropping a table | drop only its foreign keys |
| dropping a schema or a database | nothing: it stays, with its tables |
| dropping a partition | `CONVERT PARTITION … TO TABLE …`, which keeps its rows in a table of their own |
| MariaDB's `DROP SYSTEM VERSIONING`, which deletes the history of a table | nothing: the table stays versioned |
| renaming a column | a new column, and a copy of the values |
| MariaDB's `CHANGE`, which can rename one | `MODIFY`, to change its type |
| renaming a table or a schema, or moving a table to another schema | a new table, and a copy of the rows |
| `TRUNCATE`, of a table or a partition | a `DELETE`, if the rows have to go |
| `CREATE OR REPLACE` of a table or a database, which drops the one that is there | `CREATE` |
| `CASCADE` when dropping a type, a domain, a collation or an extension on PostgreSQL, which drops the columns that use it | the same without `CASCADE` |

This is about `up()`. A [`down()`](reversal.md#reversiblemigration) can drop what `up()` made. In production, the command [refuses to run](down.md#in-production) one that can erase data.

Dropping an index, a constraint, a trigger, a view, a routine, a default or a `NOT NULL` passes. A temporary table can go by `DROP TEMPORARY TABLE` on MariaDB, and by `ON COMMIT DROP` on PostgreSQL.

The SQL is read as the server reads it. Words in strings, comments and quoted names do not count. What MariaDB runs inside `/*! … */` does, and so does the code of a `DO` on PostgreSQL. The body of a routine counts on MariaDB, and not on PostgreSQL, where it is a string.

This guards against mistakes, and is not a barrier: a `DELETE` is not seen, nor SQL that `EXECUTE` builds. A project can turn it off in its [policy file](policy.md#rule), as `Rule::NoDrop`.

## `Target` and `Engine`

A `Target` is the server a plan is for. It takes a dialect of sql-builder, with the server's version:

```php
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

new Target(Dialect::fromPdo($pdo));     // the server at hand
new Target(new MariaDbDialect('12.3')); // one that is not
```

A [`Database`](connection.md#database) has the one of its server.

`$engine` says which `Engine` it is: `Engine::MariaDB` or `Engine::PostgreSQL`. Any other server is refused with an `UnsupportedTargetException`, MySQL and SQLite included, and so is a dialect with no version.

sql-builder refuses a version before MariaDB 12.3 or PostgreSQL 18 as the dialect is made.

Three classes are internal, and can change in any release: `PdoText`, which finds the placeholders in a statement and writes a builder's `?` for PDO (`fromBuilder()`), `DropGuard`, which reads a statement with no comments and no quoted text (`outline()`), finds what it drops (`refusal()`) and refuses the migration (`check()`), and `DataLoss`, which says whether a step can erase data (`isPossible()`). So are `reverse()` of a `PlannedStep`, which gives the step that undoes it, and `reversalOf()` of a `PlannedMigration`, which gives what undoes only its first steps.
