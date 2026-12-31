# migrations

[![CI](https://github.com/rak200/migrations/actions/workflows/ci.yml/badge.svg)](https://github.com/rak200/migrations/actions/workflows/ci.yml)
[![Mutation testing](https://img.shields.io/badge/Infection-min%20covered%20MSI%20100%25-brightgreen?logo=php&logoColor=white)](infection.json5.dist)
[![Latest tag](https://img.shields.io/github/v/tag/rak200/migrations?sort=semver)](https://github.com/rak200/migrations/tags)
[![PHP](https://img.shields.io/badge/php-8.4%2B-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen?logo=php&logoColor=white)](https://phpstan.org/)
[![Code style](https://img.shields.io/badge/code%20style-PHP--CS--Fixer-blue?logo=php&logoColor=white)](.php-cs-fixer.dist.php)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

Database migrations for PHP 8.4+, on [rak200/sql-builder](https://github.com/rak200/sql-builder), for MariaDB 12.3+ and PostgreSQL 18+.

**Not usable yet.** Its command writes migrations, checks them, compares them with a database, applies them, undoes them, settles one that stopped halfway, starts on a database that is older than them, and accepts what a new release of rak200/sql-builder writes in another way. Names can still change.

The reference is in [docs/](docs/README.md), and what comes next in [ROADMAP.md](ROADMAP.md).

## License

[MIT](LICENSE)
