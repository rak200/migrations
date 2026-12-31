# Documentation

| Page | What it covers |
| --- | --- |
| [Migrations](migrations.md) | writing a migration, raw SQL, its version, and finding the ones a project has |
| [The plan](plan.md) | every statement a run would execute, for one server, and what is refused |
| [The command](command.md) | the verbs, in a terminal or a pipeline: writing a migration, printing its SQL, checking them all, applying them, undoing them, settling one that stopped halfway, starting on an older database, accepting what a new release writes, and asking what a database has |
| [The policy file](policy.md) | what a project says of its migrations: folders, servers, connections, and the rules that are off |
| [The connection](connection.md) | the database a project means and the one it reached, what is set on it, and a failure to connect |
| [The history](history.md) | the table of what ran on a database: where it is, what it holds, and when it is refused |
| [What a database has](status.md) | which migrations ran on a database, which are pending, and what would stop a run |
| [Applying migrations](migrate.md) | when a person is asked, what a run does before the first one, what a failure leaves with a transaction and without, and what to do with a late one |
| [Undoing migrations](down.md) | how far back to go, one that stopped halfway, who is asked, what is refused, in production above all, and what a failure leaves |
| [What undoes a migration](reversal.md) | the SQL that is recorded to undo one, when there is none, writing a `down()`, and what can erase data |
| [Settling a migration](resolve.md) | what ran of a migration that stopped halfway, and recording what a person says: that the database has all of a migration, or nothing of it |
| [A database older than its migrations](baseline.md) | recording which migrations such a database has, where its first tables come from, and what to do after a dump is loaded |
| [One run at a time](runs.md) | the lock of a run, how long a statement waits for one, what a run waits for, and stopping it |
| [When an applied migration changes](changes.md) | what is recorded of a migration, how a change in it is noticed later, and what to do then |
| [Accepting other SQL](accept.md) | what to do when a new release of rak200/sql-builder writes an applied migration in another way, and the file that says so to every database |
