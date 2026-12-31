# The policy file

What a project decides of its migrations is in one PHP file, `migrations.php`, at the project's root. It says where the migrations are, which servers they run on, how to connect, which environments are for development, how long a statement waits for a lock, and which rules are off:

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
    ))
    ->development('local', 'ci');
```

The file is tracked with the code, so a password never goes in it. The function of `connect()` says where to find one, such as an environment variable.

The [command](command.md) looks for it in the current folder, or where `--config=` says, and `Policy::load()` reads it. Beside it there can be [`migrations.accepted.json`](accept.md#the-file), which [`accept`](accept.md) writes, and it reads that too.

## `Policy`

These write the policy. A second call of `history()`, `codeVersion()`, `lockTimeout()`, or of `lockTimeoutIn()` for the same environment, takes the place of the first. Any other adds to it:

| Method | What it says |
| --- | --- |
| `Policy::create()` | nothing yet, with every rule on |
| `targets(?string $mariadb, ?string $pgsql, SchemaNames $schemas, UuidStorage $uuids)` | the oldest version of each engine that the project runs on, and how it uses MariaDB, as below |
| `folders(string $pattern, string ...$others)` | the [folders](migrations.md#folders) of migrations, from the one the file is in |
| `searchPath(string $schema, string ...$others)` | where PostgreSQL looks for a name with no schema, in this order. A new table goes to the first of them that is there. Without it, the server's own setting stays |
| `connect(string $name, Closure $connect)` | how to connect to a database. The function returns a [`Connection`](connection.md#connection), and is called only when a command uses the database |
| `history(string $name, bool $ownDatabase)` | where the [history](history.md#where-it-is) is, when not in the usual place |
| `codeVersion(string\|false\|null $version)` | the version of the project's code, such as its commit, for the [history](history.md#what-it-holds). It can come from `getenv()` too, as in a [`Connection`](connection.md#connection) |
| `development(string $environment, string ...$others)` | the environments that are for development. Every other one is production, where `migrate`, `resolve` and `baseline` [ask a person first](migrate.md#in-production), `down` [erases no data](down.md#in-production), and `accept` [only shows](accept.md#where-to-type-it). So one that is forgotten here costs a question or a refusal, and no more. One that should not be here can cost data |
| `lockTimeout(string $limit)` | how long a statement [waits for a lock](runs.md#waiting-for-a-lock), such as `4s`, or `none`. Without it, 2 s |
| `lockTimeoutIn(string $environment, string $limit)` | the same in one environment alone |
| `turnOff(Rule $rule, Rule ...$others)` | [rules](#rule) that are off in every environment |
| `turnOffIn(string $environment, Rule $rule, Rule ...$others)` | rules that are off in one environment alone |

An environment is the one that the [connection](connection.md#connection) gives, written the same way: `CI` is not `ci`.

Two enums of sql-builder, in `targets()`, say how a project uses MariaDB. The dialect of the application has to have the same:

| On MariaDB | Without it | With it |
| --- | --- | --- |
| `schemas: SchemaNames::Database` | `rep.users` is the table `rep_users` | it is the table `users` of the database `rep` |
| `uuids: UuidStorage::Native` | a UUID column is a `BINARY(16)` | it is a `UUID`, MariaDB's own type. sql-builder says [when that suits a project](https://github.com/rak200/sql-builder/blob/master/docs/dialects.md#mariadbs-own-uuid-type) |

The `Target` of a [`Database`](connection.md#database) has both. One made with `Dialect::fromPdo()` has neither.

Choose before the first migration runs. Changed later, either makes the migrations it touches [give other SQL than what ran](changes.md), since a new database would differ from the ones there are. That is nothing to [accept](accept.md#what-to-look-at).

And these read it:

```php
$policy = Policy::load('/var/www/app/migrations.php');

$policy->targets;                 // ['mariadb' => Target, 'pgsql' => Target]
$policy->folders;                 // the Folders
$policy->searchPath;              // the schemas of searchPath(), or none
$policy->history;                 // the name of the history: 'migrations', or another
$policy->historyOwnDatabase;      // whether it is in a database of its own, on MariaDB
$policy->codeVersion;             // the version of the project's code, or null
$policy->accepted;                // the Acceptances: the SQL that is accepted in the place of what ran
$policy->connections();           // the names of the connections
$policy->connection();            // calls the function of 'default'
$policy->connection('test');      // or the one of another name
$policy->isProduction('ci');      // whether an environment is production
$policy->lockTimeoutFor('ci');    // the LockTimeout of an environment
$policy->off('production');       // the rules that are off in an environment
$policy->off();                   // the rules that are off in every one
```

`load()` refuses a file with something missing or wrong, before anything runs. An `InvalidPolicyException` says what it is, and the line:

> /var/www/app/migrations.php, line 7: Migrations run on MariaDB from 12.3 and on PostgreSQL from 18.

`connection()` refuses a name that the file does not have, and says little of [a failure to connect](connection.md#when-it-cannot-connect).

The class that includes the file, and a migration too, is `PhpFile`, with `load()`. It is internal, and can change in any release.

## `Rule`

Every rule is on until the file turns it off, and no option of a command does that:

```php
->turnOffIn('ci', Rule::RightDatabase)
```

| Rule | What it asks | What turning it off allows |
| --- | --- | --- |
| `Rule::NoDrop` | that a migration [drops, renames and truncates nothing](plan.md#nothing-is-dropped), and that in production `down` [erases no data](down.md#in-production) | all of that |
| `Rule::OneRun` | that there is [one run at a time](runs.md#the-lock) | two at once, which can apply the same migration twice |
| `Rule::RightDatabase` | that the connection names its database, and that the server [gives the same name](connection.md#the-right-database) | any database, such as one in a container that is created on each run. In an environment for development, `down` can then [erase the data of a wrong one](down.md#in-production) |
| `Rule::StrictMode` | that MariaDB [refuses a value that does not fit](connection.md#what-is-set) | a value cut to fit, with no error |

What keeps the run itself sound is not a rule, and cannot be turned off.
