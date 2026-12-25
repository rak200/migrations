# CLAUDE.md

Guidance for Claude Code when working in this repository.

@.rak200/CONVENTIONS.md
@vendor/rak200/coding-standard-php/CONVENTIONS.md

> If `.rak200/` is empty, the clone skipped its submodule:
> `git submodule update --init --recursive`. If the second import is missing, run
> `composer install` — PHP development needs it anyway.

## What this repository is

**rak200/migrations** is a PHP 8.4+ library that applies versioned changes to a database, written
with the builders of rak200/sql-builder, on MariaDB and PostgreSQL. So far it has the first types of
its API, and no runner. What each class does is in [docs/](docs/README.md).

## Architecture

```
src/               # Migration, Version, and Folders, which finds each MigrationFile
└── Exception/     # what the library throws
tests/
├── Unit/          # one class per unit, each naming what it covers
└── Integration/   # EngineTest, on MariaDB and PostgreSQL (group `database`)
docs/              # one page per unit, indexed by docs/README.md
```
