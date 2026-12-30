# The connection

A migration runs on the database that the project named, and on no other, with the settings that its statements take for granted. The project opens the connection. The library asks the server which database it is, and sets the rest.

## `Connection`

What the function of [`connect()`](policy.md#policy) returns: a connection that is open, and what the project knows of its database.

| Member | What it is |
| --- | --- |
| `__construct(PDO $pdo, string\|false\|null $environment, array\|string\|false\|null $database = null)` | takes the three |
| `$pdo` | the connection, of a user who can change tables |
| `$environment` | the environment the database belongs to, such as `production` or `ci`. Without one, an `InvalidPolicyException` |
| `$databases` | a list of the [names its database can have](#the-right-database). The constructor takes one name, or a list |

`getenv()` gives false for a variable that is not there. That and an empty string count as nothing, in a list too.

It connects to the server itself. A pooler that shares connections between transactions, such as PgBouncer in transaction mode, would lose what is set below, and the [lock of a run](runs.md#the-lock) too.

## `Database`

Making a `Database` checks a connection and sets it, and writes nothing:

```php
use Rak200\Migrations\Database;

$database = new Database($policy->connection(), $policy);

$database->name;        // 'db-1/app', as the server calls it
$database->target;      // the Target, for a Plan
$database->pdo;         // the same connection, ready for the migrations
$database->environment; // the one that the Connection says
$database->lockTimeout; // how long a statement waits for a lock on it
```

A third argument takes the place of the [limit of the policy](runs.md#waiting-for-a-lock) on this connection. `set()`, which makes the settings again, and `run()` and `execute()`, with which the library runs its statements, are internal, and can change in any release.

It refuses:

- a database that [is not the one named](#the-right-database), or that has no name given, with a `ConnectionException`;
- a connection that chose no database, which MariaDB allows, with a `ConnectionException`. Its DSN takes one, as in `dbname=app`;
- a connection with a transaction open, with a `ConnectionException`. On MariaDB the first change to a table would commit what the project left in it;
- a server that is not a MariaDB from 12.3 or a PostgreSQL from 18, or an engine that is not in the `targets()` of the policy, with an `UnsupportedTargetException`.

### The right database

A development machine can reach production by mistake, through a tunnel for example. So the project says which database it expects, the server says which one it is, and nothing runs unless the two agree:

| Engine | A name | What it is made of |
| --- | --- | --- |
| MariaDB | `db-1/app` | `@@hostname`, and the database in use |
| PostgreSQL | `7412345678901234567/app` | the system identifier, which a server gets when it is created, and the database in use |

With no name given, the message has the line to paste:

```
The connection does not say which database it is for, so nothing ran. If this is the right one, name it in the Connection:

  database: 'db-1/app',
```

The policy file is the same in every environment and the name is not, so it is better read from outside, such as from an environment variable. A list takes more than one, as for a test database:

```php
database: ['db-1/app', 'db-1/app_test'],
```

Some databases that differ have the same name:

- **A physical copy of a PostgreSQL server keeps its identifier**: a backup of its files that was restored, a replica, a copy of its volume. A staging server made that way has production's name until its database is renamed.
- Two MariaDB servers can have the same hostname.

And some names change: a container gets another hostname each time it is created, unless it has a fixed one, `hostname:` in Compose. Where that cannot be, as in CI, a project can turn [`Rule::RightDatabase`](policy.md#rule) off for the environment. Nothing notices a wrong database there then, and [`down`](down.md#in-production) can erase its data.

### What is set

| Engine | What is set | So that |
| --- | --- | --- |
| both | PDO throws on an error | none goes unseen |
| both | native prepares | `prepare()` refuses a string with two statements. `exec()` would run both, so nothing goes through it |
| both | PDO gives a row as the server does, with the names of its columns, `NULL` and numbers unchanged | what the [history](history.md) holds is read in one way |
| both | UTF-8 | text arrives as it was written |
| both | a [limit on the wait for a lock](runs.md#waiting-for-a-lock) | a change that waits for a table does not stop the site for long |
| both | a transaction that does nothing ends after 30 s, and a session after 10 minutes | a runner that hangs does not keep its locks |
| MariaDB | `autocommit` on | what runs outside a transaction is kept |
| MariaDB | the checks of foreign keys, unique keys and constraints on | no row passes that breaks one |
| MariaDB | `sql_mode`, with `STRICT_ALL_TABLES`, `ERROR_FOR_DIVISION_BY_ZERO`, `NO_AUTO_CREATE_USER` and `NO_ENGINE_SUBSTITUTION` alone | a value that does not fit is refused, and a string or a quote is read in one way |
| MariaDB | `max_error_count` to 64 | there is room for the warning that [rows stay](migrate.md#tables-with-no-transactions) of what failed |
| PostgreSQL | `standard_conforming_strings` on | a backslash in a string is only that |
| PostgreSQL | `search_path`, when the policy has a [`searchPath()`](policy.md#policy) | a name with no schema is looked for in the same place everywhere |

A run makes all of it again before each migration, and with it the database that the connection chose, or the `search_path` that it had. So none starts with what another one changed.

Anything else stays as it was, such as the time zone. So does a limit on how long a statement runs, `max_statement_time` on MariaDB and `statement_timeout` on PostgreSQL, which would end a long `ALTER TABLE`. And so does the collation of a connection that is already in UTF-8, since a view keeps the one it was created with, and has to work with the application's.

Without the strict part, MariaDB cuts a value to fit and reports success, so a column made shorter loses the end of what it holds. An old database may need that, and [`Rule::StrictMode`](policy.md#rule) turned off removes `STRICT_ALL_TABLES`.

A trigger or a routine keeps the `sql_mode` it was created with. One that a migration creates is strict for the application too, even when the application's own connection is not.

## When it cannot connect

`Policy::connection()` throws a `ConnectionException` with the code alone, since what the driver says can name the user and the server:

> The connection 'default' failed: SQLSTATE[HY000] [1045].

The rest is in `getPrevious()`, and `-v` shows it in [the command](command.md#status). PostgreSQL's driver gives the same code, `SQLSTATE[08006] [7]`, whatever the cause.
