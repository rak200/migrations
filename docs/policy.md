# The policy file

What a project decides of its migrations is in one PHP file, `migrations.php`, at the project's root. It says where the migrations are, which servers they run on, how to connect, and which rules are off:

```php
use Rak200\Migrations\Connection;
use Rak200\Migrations\Policy;

return Policy::create()
    ->targets(mariadb: '12.3', pgsql: '18')
    ->folders('src/modules/*/migrations')
    ->connect('default', static fn (): Connection => new Connection(
        pdo: openMyDatabase(),
        environment: getenv('APP_ENV'),
        database: getenv('DATABASE_ID'),
    ));
```

The file is tracked with the code, so a password never goes in it. The function of `connect()` says where to find one, such as an environment variable.

The [command](command.md) looks for it in the current folder, or where `--config=` says, and `Policy::load()` reads it.

## `Policy`

These write the policy, and each call adds to the ones before:

| Method | What it says |
| --- | --- |
| `Policy::create()` | nothing yet, with every rule on |
| `targets(?string $mariadb, ?string $pgsql, SchemaNames $schemas)` | the oldest version of each engine that the project runs on |
| `folders(string $pattern, string ...$others)` | the [folders](migrations.md#folders) of migrations, from the one the file is in |
| `connect(string $name, Closure $connect)` | how to connect to a database. The function returns a [`Connection`](#connection), and is called only when a command uses the database |
| `turnOff(Rule $rule, Rule ...$others)` | [rules](#rule) that are off in every environment |
| `turnOffIn(string $environment, Rule $rule, Rule ...$others)` | rules that are off in one environment alone |

On MariaDB, `rep.users` is the table `rep_users`. With `schemas: SchemaNames::Database` in `targets()`, an enum of sql-builder, it is the table `users` of the database `rep`. The application has to read it the same way. A `Target` made with `Dialect::fromPdo()` does not know of this choice yet, and reads a prefix.

And these read it:

```php
$policy = Policy::load('/var/www/app/migrations.php');

$policy->targets;                 // ['mariadb' => Target, 'pgsql' => Target]
$policy->folders;                 // the Folders
$policy->connection();            // calls the function of 'default'
$policy->connection('test');      // or the one of another name
$policy->off('production');       // the rules that are off in an environment
$policy->off();                   // the rules that are off in every one
```

`load()` refuses a file with something missing or wrong, before anything runs. An `InvalidPolicyException` says what it is, and the line:

> /var/www/app/migrations.php, line 7: Migrations run on MariaDB from 12.3, and this dialect is for 11.8.

`connection()` refuses a name that the file does not have.

## `Rule`

Every rule is on until the file turns it off, and no option of a command does that:

```php
->turnOffIn('ci', Rule::RightDatabase)
```

The environment is the one that the connection gives, written the same way: `CI` is not `ci`.

| Rule | What it asks | What turning it off allows |
| --- | --- | --- |
| `Rule::NoDrop` | that a migration [drops, renames and truncates nothing](plan.md#nothing-is-dropped) | all three |
| `Rule::RightDatabase` | that the connection says the name of its database | a database whose name changes, such as in a container created on each run |

What keeps the run itself sound is not a rule, and cannot be turned off.

## `Connection`

| Member | What it is |
| --- | --- |
| `__construct(PDO $pdo, string\|false\|null $environment, string\|false\|null $database = null)` | takes what the project knows of a database |
| `$pdo` | the connection, of a user who can change tables |
| `$environment` | the environment the database belongs to, such as `production` or `ci`. Without one, an `InvalidPolicyException` |
| `$database` | the name of the database, or null. Without one, `Policy::connection()` throws, unless `Rule::RightDatabase` is off |

`getenv()` gives false for a variable that is not there. That and an empty string count as nothing, and the message says which of the two is missing.

The class that includes the file, and a migration too, is `PhpFile`, with `load()`. It is internal, and can change in any release.
