# What undoes a migration

When [`migrate`](migrate.md) applies a migration, it also records the SQL that undoes it, in the [history](history.md) of the database. So that SQL is there when the file was edited since, or is gone. [`down`](down.md) runs it.

Most migrations have nothing to write for that, since a builder knows what undoes it:

| The step | To undo it |
| --- | --- |
| `Table::create()` | drop the table |
| `Table::alter()`, with a new column, index or constraint | drop each of them |
| `modifyColumn($column, from: $was)` | change the column back |
| `dropIndex($index)`, or `dropConstraint($constraint)` | make it again |

The last two need the whole definition of what was there, and not its name alone. A change from [`Schema::diff()`](https://github.com/rak200/sql-builder/blob/master/docs/schema-diff.md) has it already. The docs of sql-builder say the same [of every builder](https://github.com/rak200/sql-builder/blob/master/docs/migrations.md#what-reverses-to-what).

The last step is undone first.

## When nothing undoes it

One step with no way back is enough for the migration to have none:

| The step | Why |
| --- | --- |
| raw SQL | it does not say what it changes |
| a builder that writes rows | the values of before are nowhere |
| anything with `IF NOT EXISTS` | what is there can be older than the migration, and it would be dropped |
| a `GRANT` | the user can have had the privilege before, and would lose it |
| a change that does not hold what was there, such as a `modifyColumn()` with no `from` | nothing says what to put back |

`migrate` applies it all the same. It says `Nothing undoes it.` when it asks, and with `--dry-run` it says why.

## `ReversibleMigration`

A migration can say itself what undoes it. It implements `ReversibleMigration` in the place of `Migration`, and has a `down()`:

```php
use Rak200\Migrations\RawSql;
use Rak200\Migrations\ReversibleMigration;
use Rak200\SqlBuilder\Dialect\Dialect;

return new class implements ReversibleMigration {
    public function up(Dialect $dialect): iterable
    {
        yield new RawSql(
            mariadb: 'CREATE TRIGGER …',
            pgsql: ['CREATE FUNCTION …', 'CREATE TRIGGER …'],
        );
    }

    public function down(Dialect $dialect): iterable
    {
        yield new RawSql(
            mariadb: 'DROP TRIGGER …',
            pgsql: ['DROP TRIGGER …', 'DROP FUNCTION …'],
        );
    }
};
```

- Its steps are in the order they run, so what `up()` made last goes first.
- It takes the place of all that the builders of `up()` would give, and not only of what they do not.
- `return [];` says that there is nothing to undo, such as for rows that were corrected.
- It is for all of the migration. So where that [stopped halfway](down.md#one-that-stopped-halfway), `down` does not run it.
- It can drop what `up()` made: [the rule against that](plan.md#nothing-is-dropped) is about `up()`. [Anything else that the plan refuses](plan.md#what-it-refuses) is refused here too, before the run applies anything.
- Where `up()` cannot run in a transaction, the class implements [`NonTransactionalMigration`](migrate.md#nontransactionalmigration) too, and then neither of the two runs in one.

One that is written or corrected after the migration ran is recorded by [`resolve --applied=`](resolve.md#other-uses), and by nothing else.

## What can erase data

Whether undoing it can erase data is recorded too. In production, [`down`](down.md#in-production) refuses to run what can. All that is not known to keep the data counts:

- a table or a column that is dropped, a sequence that is dropped or changed, and a view, a type or a schema that is dropped with `CASCADE`;
- a column that changes its type, even to a wider one, or that becomes generated, or is no more;
- a table or a column that changes its character set;
- raw SQL, and a builder that reads or writes rows;
- on MariaDB, a `TIMESTAMP` that takes no `NULL` any more: the server writes the time of now over each `NULL`, and gives no error. With [`Rule::StrictMode`](policy.md#rule) off, it writes a 0 or an empty text over it in the other types too;
- on MariaDB, a column that gets `AUTO_INCREMENT`: each 0 and each `NULL` gets a new number.

An index, a constraint, a view, a default, a comment, a name or a privilege can come and go, and no data is lost. Where a row does not fit, the server refuses the change.

## On MariaDB

- **A foreign key leaves its index behind.** Where there was none, the server made one for the key, and it stays when the key goes. It does no harm, and the migration can run again.
- **An index that a foreign key uses is not dropped**, with the error 1553. A new index on a column that has a foreign key already is one: the key uses it from then on. A `down()` for it drops the key first, and makes it again at the end.
- **`algorithm()` and `lock()` stay in what undoes the step**, and the way back can take more work. A column gets wider with `AlterAlgorithm::Instant`, but not narrower, and the server refuses that with the error 1846. A `down()` for it leaves them out.

In the last two nothing is lost, as the server refuses the statement before it changes anything.

## `Reversal`

```php
$reversal = $plan->migrations[0]->reversal(); // of a migration that is going to run
$reversal = $attempt->recorded->reversal();   // of one that ran, or null when nothing undoes it
```

| Member | What it is |
| --- | --- |
| `$steps` | the steps in the order they run, each as a list of `PreparedStatement`. With none, there is nothing to undo |
| `$inTransaction` | whether it can run in a transaction. It does not say whether MariaDB has [a table with none](migrate.md#tables-with-no-transactions) in it |
| `$erases` | whether it can erase data |
| `$reason` | why nothing undoes the migration, or null |
| `statements()` | every statement, in the order they run |

A `Reversal` with a `$reason` has no steps, and it is recorded as `NULL`. Any other is recorded in the form of [the SQL that applies it](changes.md#what-is-recorded), with two things more:

```json
{"format":1,"transaction":false,"erases":true,"steps":[[{"sql":"DROP TABLE `plans`","parameters":[]}]]}
```
