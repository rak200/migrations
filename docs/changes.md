# When an applied migration changes

A migration edited after it ran leaves databases that differ, with no sign of it. A new release of rak200/sql-builder can do the same without anyone editing a file. So what runs is recorded, and the file is rendered again later and compared with the record. Nothing runs again, and no file is rewritten.

The record is in the [history](history.md) of the database, and [`status`](status.md) compares all of it with the files.

## `RecordedMigration`

What there is to record of a migration of a [plan](plan.md):

```php
use Rak200\Migrations\Direction;
use Rak200\Migrations\RecordedMigration;

$migration = $plan->migrations[0];
$recorded = RecordedMigration::fromPlan($migration, $migration->reversal());

$recorded->target;       // the Target it was rendered for
$recorded->checksum;     // the SHA-256 of its statements and of the values they bind
$recorded->fileChecksum; // the SHA-256 of its file
$recorded->sql;          // the statements and the values themselves, as JSON
$recorded->downSql;      // what undoes it, as JSON too, or null when nothing does

$recorded->statements();                // the statements, as a PreparedStatement each
$recorded->statements(Direction::Down); // the ones that undo it, or none
$recorded->reversal();                  // what undoes it, as a Reversal, or null
```

`compare()` renders the file as it is now, for the server and the version recorded. It gives a `Difference`, or null when the SQL is the same:

```php
$difference = $recorded->compare($file); // a MigrationFile

if ($difference !== null) {
    echo $difference;
}
```

- An edit that gives the same SQL is no difference: a comment, or other builders that write the same.
- A value counts with its type: `1`, `1.0` and `'1'` are three values.
- Line endings do not count, since they come from how a file was checked out.
- [What undoes it](reversal.md) does not count either. When only that is new, [`resolve --applied=`](resolve.md#other-uses) records it. `renewed()`, which gives what there is to record then, is internal, and can change in any release.

## `Difference`

As text, it says which file changed, why, and the SQL of then and of now:

```
migrations/20261216143000_add_plan_to_users.php gives other SQL than what ran. It was edited since.

Where they differ, this ran:

ALTER TABLE `users` ADD COLUMN `plan_id` INT NULL;

Where they differ, it gives this now:

ALTER TABLE `users` ADD COLUMN `plan_id` BIGINT NULL;
```

| Member | What it is |
| --- | --- |
| `$file` | the `MigrationFile` |
| `$edited` | whether the file was edited since it ran. If it was not, what changed the SQL is a new release of rak200/sql-builder, `schemas` or `uuids` in the [policy file](policy.md#policy), or something else that the file uses, such as a class of the application |
| `$ran`, `$now` | the statements of then and of now, from the first that differs to the last. The ones equal before and after them are left out |
| `$error` | why the file cannot be rendered now, which is a difference too, or null |

## What is recorded

`$sql` holds the steps, and the statements of each, as they ran:

```json
{"format":1,"steps":[[{"sql":"INSERT INTO `plans` (`name`, `price`) VALUES (?, ?)","parameters":["Pro",{"float":"9.9"}]}]]}
```

- A float has the digits that read back as the same one, whatever `php.ini` says. Text that is not UTF-8 is `{"base64":"…"}`.
- `format` is the version of this form. A form that the release at hand does not read is refused with an `InvalidRecordException`.

What undoes the migration is in `$downSql`, [with two things more](reversal.md#reversal).

The class that writes and reads both is `RecordedSql`: `encode()` and `decode()`, `encodeReversal()` and `decodeReversal()`, `identify()`, which tells a statement from another, and `checksum()`. It is internal, and can change in any release.
