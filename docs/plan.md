# The plan

MariaDB cannot undo a change to a table. So every statement of every migration is written before the first one runs, and one that cannot be written for the server stops the run with nothing applied.

## `Plan`

A `Plan` takes a target and the migrations, and holds what is going to run. It runs nothing, and needs no connection:

```php
use Rak200\Migrations\Plan;
use Rak200\Migrations\Target;
use Rak200\SqlBuilder\Dialect\Dialect;

$target = new Target(Dialect::fromPdo($pdo));
$plan = new Plan($target, ...$folders->migrations());

foreach ($plan->migrations as $migration) {
    $migration->file; // the MigrationFile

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

`$folders` is a [`Folders`](migrations.md#folders). The parts of a plan are a `PlannedMigration` for each file, a `PlannedStep` for each step, and sql-builder's `PreparedStatement` for each statement. A step can have several: PostgreSQL creates a table and its index in two.

## What it refuses

An `InvalidMigrationException` names the file and the step, counted from 1, and nothing else of the plan is kept:

| Refused | What to do |
| --- | --- |
| something the builder cannot write for that server | what its message says |
| raw SQL with nothing for that engine | give its SQL, or `[]` |
| a `?` or a `:name` that no value goes with, which PDO would wait for | bind it with a builder, or write `??` for PostgreSQL's `?` operator |
| `Expr::param()` with no value, which would write `NULL` | give the value, or `null` itself |
| `concurrently()` on PostgreSQL, for now: when it fails, an invalid index stays behind | build the index without it |
| anything that is not a step, such as a string | use a builder or a `RawSql` |

The plan does not read raw SQL for mistakes. The server finds those when it runs.

## `Target` and `Engine`

A `Target` is the server a plan is for. It takes a dialect of sql-builder, with the server's version:

```php
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;

new Target(Dialect::fromPdo($pdo));     // the server at hand
new Target(new MariaDbDialect('10.11')); // one that is not
```

`$engine` says which `Engine` it is, and `oldest()` the first version that migrations run on:

| `Engine` | `oldest()` |
| --- | --- |
| `Engine::MariaDB` | 10.11 |
| `Engine::PostgreSQL` | 15 |

Any other server is refused with an `UnsupportedTargetException`, MySQL and SQLite included.

`PdoText`, which finds the placeholders in a statement and writes a builder's `?` for PDO (`fromBuilder()`), is internal and can change in any release.
