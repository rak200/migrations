# One run at a time

A run [applies migrations](migrate.md) to a database, or [undoes them](down.md). While one is going on, a lock keeps a second one out. A statement that waits for a table gives up before the site stops behind it. The run says what it waits for, and `cancel` stops it from another terminal.

## The lock

A run takes an advisory lock before it reads the [history](history.md) for its plan, on the connection that runs its migrations. It tries once. A second run changes nothing, exits 4, and says whose the first is:

> Another run is going on in db-1/app, so nothing ran. It is of deployer from 10.0.0.5, in session 61.

With nothing pending `migrate` takes no lock, and exits 0 even while another run goes on. [`resolve`](resolve.md) and [`baseline`](baseline.md) take it too, to record what a person says.

- There is one lock for each history. Two projects in one database, each with [its own](history.md#where-it-is), can run at the same time.
- The server frees it when the session ends, however it ends. When a runner is killed, that is at once, or when the statement that it left on the server ends.
- A runner that hangs does not keep it for long: the server ends a transaction that does nothing after 30 s, and a session after 10 minutes.

With [`Rule::OneRun`](policy.md#rule) off there is no lock. The project then has to see to it that one run goes on at a time, and `watch` and `cancel` find none.

## Waiting for a lock

A change to a table waits until every transaction that used the table ends. What comes after the change waits behind it, reads included, so one long report can stop a site. That is why a statement waits 2 s for a lock, and then gives up.

The [policy file](policy.md#policy) says another limit, for every environment or for one alone:

```php
->lockTimeout('4s')
->lockTimeoutIn('production', '1s')
```

It is in seconds. `none` is no limit, for an application in maintenance. For one run alone, `migrate` and `down` take `--lock-timeout=`.

A statement that gave up is tried again after 1 s, then 2 s and then 4 s, and the sessions behind it pass meanwhile. The fourth time that it gives up, it fails.

- **[In a transaction](migrate.md#in-a-transaction-or-not), the whole migration is tried again**, since all of it was undone. Outside one, only the statement is, since it did nothing.
- **What took longer than 5 s is not tried again**, since all of it would be done again. So with a limit of 5 s or more there is one try.
- **[What can have left something](migrate.md#what-can-leave-something) is not tried again**, such as a procedure, which can commit a part of what it does.

A statement that the server ended because of a deadlock counts as one that gave up.

The limit is for each wait, and not for the site. Four tries of 2 s can hold it for 8 s, and a migration in a transaction keeps the locks that it has until it ends.

`LockTimeout` is a limit, with its `$seconds`, which are null for `none`. As the third argument of a [`Database`](connection.md#database), it does what `--lock-timeout=` does:

```php
new Database($policy->connection(), $policy, new LockTimeout('10s'));
```

## What a run waits for

PHP stands still while a statement runs. So `migrate` and `down` start a `watch` beside them, a process of its own that writes to the same output:

```
20261218101500_add_plan_to_users
  ALTER TABLE users ADD COLUMN plan_id INT REFERENCES plans (id)
    1 s: waiting for a lock. Sessions that block it: 58. Sessions that wait behind it: 4.
  Applied in 1.6 s.
```

- It connects once the run has the lock, so a run takes one connection more. When it cannot connect, it says so in one line, and the run goes on.
- It ends with the run, also when the runner is killed.
- There is none where PHP cannot start a process, such as with `proc_open()` turned off, on Windows, or with [`Rule::OneRun`](policy.md#rule) off.

From another terminal, `watch` shows the same of any run that is going on:

```
$ vendor/bin/migrations watch
The run is of deployer from 10.0.0.5, in session 61.

ALTER TABLE users ALTER id TYPE BIGINT
  1 s: waiting for a lock. Sessions that block it: 58. Sessions that wait behind it: 0.
  2 s: waiting for a lock. Sessions that block it: 58. Sessions that wait behind it: 12.
  5 s: running. Sessions that wait behind it: 12.

The run ended.
```

It says nothing of a statement in its first second. After that it speaks more seldom as the statement takes longer, and at least once a minute. The time is since the statement began.

How much it can say is up to the server:

| | PostgreSQL | MariaDB, with the `PROCESS` privilege | MariaDB, without it |
| --- | --- | --- | --- |
| waiting for a table | the sessions that block it | the sessions with a transaction open, the oldest first. The server does not say which of them has the table | only that it waits |
| waiting for a row | the sessions that block it | the sessions that block it | `running`, since the server does not say that it waits |
| the sessions behind it | how many | how many. For a table, all that began to wait for one after it, since the server does not say which | nothing |

## Stopping a run

Killing the runner does not stop its statement. The server goes on with it, and the site waits behind it. Outside a transaction, what it changes then stays, with nobody to record it. Only a wait for a table on MariaDB ends by itself, about a second after the runner. `cancel` stops the statement on the server, and waits for the run to end:

```
$ vendor/bin/migrations cancel
Stopping after 34 s: ALTER TABLE users ALTER id TYPE BIGINT
The run ended.
```

- It works on a statement that waits and on one that runs, and also when the runner is gone.
- The statement leaves nothing behind, with [the same exceptions](#waiting-for-a-lock) as one that gave up. The run fails, and a runner that is still there writes the code of the error to the [history](history.md): `1317` on MariaDB, and `57014` on PostgreSQL. In an environment for development, `down` [can undo](down.md#one-that-stopped-halfway) the steps that ran before it.
- It stops only a statement of a migration, and never what the runner writes to the history.
- The user of the run can do it, so the same connection is enough. Another user needs the server's own right to end the statements of others.

After 10 s with nothing to stop, or with a statement that has not ended yet, it exits 4. To undo a long statement can take as long as it took.

## Inside

These classes are internal, and can change in any release:

| Class | What it does |
| --- | --- |
| `RunLock` | takes the lock (`take()`), frees it (`release()`), finds the run that has it (`holder()`), and gives the `BusyException` that says whose it is (`busy()`) |
| `Run` | what the server shows of that run: whose it is (`owner()`), its statement (`summary()`), and for how long it goes on (`time()`) |
| `RunWatch` | what `watch` does in a terminal (`follow()`), and beside a run (`beside()`) |
| `WatchProcess` | starts the one beside a run (`start()`), tells it that the run begins (`begin()`), and ends it (`end()`). In that process, it waits for the first of the two (`wait()`) |
| `RunCancel` | what `cancel` does (`stop()`) |
| `Retries` | runs a statement (`statement()`) or work in a transaction (`transaction()`), again when it gave up (`gaveUp()`), and says whether a failure left nothing (`leftNothing()`) or left rows (`hasLeftRows()`) |

So is `--beside=`, the option of `watch` that a run starts it with.
