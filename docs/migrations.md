# Migrations

## `Migration`

A migration is a class that implements `Migration`. Its `up()` returns the steps of one change to the database. A step is a builder of [rak200/sql-builder](https://github.com/rak200/sql-builder), or a [`RawSql`](#rawsql) where the builders do not reach:

```php
use Rak200\Migrations\Migration;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;

return new class implements Migration {
    public function up(Dialect $dialect): iterable
    {
        yield Table::alter('users')->addColumn(Column::create('plan_id', DataType::Int));
    }
};
```

- `up()` runs nothing and receives no connection. The steps are rendered for the engine in `$dialect`, and [`migrate`](migrate.md) runs them.
- It has to give the same steps every time it is called, for years: it is rendered again after it ran, to [notice a change](changes.md). So it uses no date of today, no random value, and no class of the application, which can change.
- It drops, renames and truncates nothing. The plan [refuses it, and says what to write instead](plan.md#nothing-is-dropped).

[What undoes it](reversal.md) is recorded when it runs, for [`down`](down.md), and for most migrations the builders give that. One that says it itself implements [`ReversibleMigration`](reversal.md#reversiblemigration) in the place of `Migration`.

It runs in a transaction where the server can undo it. One for a statement that PostgreSQL refuses in a transaction, such as `VACUUM`, implements [`NonTransactionalMigration`](migrate.md#nontransactionalmigration) in the place of `Migration`.

The file is named `<version>_<name>.php`, with the name in lower case, such as `20261216143000_add_plan_to_users.php`. [`make`](command.md#make) writes one. It is included again each time the migration is needed, so it holds no class with a name of its own.

## `RawSql`

A step in SQL, which each engine has its own of:

```php
use Rak200\Migrations\RawSql;

yield new RawSql(
    mariadb: 'CREATE TRIGGER …',
    pgsql: [
        'CREATE FUNCTION …',
        'CREATE TRIGGER …',
    ],
);
```

- An engine takes one statement or a list of them. Each string holds one statement, and the server refuses two.
- An empty list, `[]`, says that an engine has nothing to run. An engine left out is refused.
- PostgreSQL's `?` operator is written `??`, as PDO asks, but for inside quotes and `$$ … $$`. No value is bound to raw SQL.
- It opens and ends no transaction, since the run does that itself, and on MariaDB it locks no tables. The plan [refuses both](plan.md#what-it-refuses).

A string by itself is not a step. `statements(Engine $engine)` gives the list for one engine.

## `Version`

A migration's version is the UTC time it was created, as 14 digits. `Version` holds one, and refuses anything else with an `InvalidArgumentException`, a day that does not exist included:

```php
use Rak200\Migrations\Version;

$version = new Version('20261216143000');

$version->value;   // '20261216143000'
(string) $version; // '20261216143000'
```

| Member | What it is |
| --- | --- |
| `__construct(string $value)` | reads the 14 digits, or refuses them |
| `$value` | the 14 digits |
| `__toString()` | the same, for a version used as text |
| `Version::next(?Version $after = null)` | the version of a migration made now: the time of now, or a second after `$after` when that is later |

As text, versions sort in the order of their times.

## `Folders`

`Folders` finds the migrations of a project, which says where they are in its [policy file](policy.md). It takes the folder to start from, and one or more folders in it:

```php
use Rak200\Migrations\Folders;

$folders = new Folders('/var/www/app', 'src/modules/*/migrations');

foreach ($folders->migrations() as $file) {
    $file->path;    // '/var/www/app/src/modules/blog/migrations/20261216143000_add_plan_to_users.php'
    $file->module;  // 'blog'
    $file->version; // Version of 20261216143000
    $file->name;    // 'add_plan_to_users'
}
```

- One `*` in a folder stands for the name of a module. Without one, `$module` is null.
- They come in the order of their versions. Two modules can have the same version, and are then ordered by module.
- Only files that end in `.php` count, and folders inside these are not read. A module without the folder is skipped.

`migrations()` throws an `InvalidMigrationException`, which names the file or the folder, when:

- a file that ends in `.php` has a name that is not a migration's;
- one module has the same version twice, or two folders given lead to the same file;
- a folder given does not exist. With a `*`, that is the folder the modules are in.

`create()` writes a new migration, with no steps yet, and gives its `MigrationFile`:

```php
$file = $folders->create('add_plan_to_users', 'blog');
```

The second argument is the module, and is left out where the folder has no `*`. A name that cannot be a file's, or a module that does not exist, is refused with an `InvalidArgumentException`. The rest is as in [`make`](command.md#make).

## `MigrationFile`

What `Folders` gives for each migration. Its module and its version identify it, and its name is only for people.

| Member | What it is |
| --- | --- |
| `__construct(string $path, ?string $module = null)` | reads the name of the file, and not yet the file |
| `$path`, `$module`, `$version`, `$name` | who the migration is |
| `load()` | includes the file and gives its `Migration`, or throws an `InvalidMigrationException` when it returns anything else or cannot be included |
| `checksum()` | the SHA-256 of what the file holds, whatever its line endings |
