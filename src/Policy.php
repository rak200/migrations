<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Closure;
use InvalidArgumentException;
use PDOException;
use Rak200\Migrations\Exception\ConnectionException;
use Rak200\Migrations\Exception\InvalidMigrationException;
use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\Exception\UnsupportedTargetException;
use Rak200\SqlBuilder\Dialect\MariaDb\MariaDbDialect;
use Rak200\SqlBuilder\Dialect\MariaDb\SchemaNames;
use Rak200\SqlBuilder\Dialect\MariaDb\UuidStorage;
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\Utils\Arr;
use Rak200\Utils\File;
use Rak200\Utils\Path;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

use function get_debug_type;

/**
 * What a project decides of its migrations: the servers, the folders, the connections, how long a
 * statement waits for a lock, and the rules that are off.
 *
 * The project writes it in a file that returns it, and that is tracked with the code. So a rule is
 * turned off where a person reviews it, and not by an option of a command.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final class Policy
{
    /**
     * The oldest server of each engine that the project runs on, by the engine's value.
     *
     * @var array<string, Target>
     */
    public private(set) array $targets = [];

    /** Where the migrations are. */
    public private(set) Folders $folders;

    /**
     * Where PostgreSQL looks for a name with no schema. With none, the server's own setting stays.
     *
     * @var list<string>
     */
    public private(set) array $searchPath = [];

    /** The name of the {@see History}. */
    public private(set) string $history = 'migrations';

    /** Whether the {@see History} is in a database of its own, on MariaDB. */
    public private(set) bool $historyOwnDatabase = false;

    /** The version of the project's code, for the {@see History}, or null when the project does not say it. */
    public private(set) ?string $codeVersion = null;

    /** The SQL that the project accepts in the place of what ran, which is in a file beside the one of the policy. */
    public private(set) Acceptances $accepted;

    /** @var list<string> */
    private array $patterns = [];

    /** @var array<string, Closure(): mixed> */
    private array $connections = [];

    /** How long a statement waits for a lock, where the environment has no limit of its own. */
    private LockTimeout $lockTimeout;

    /** @var array<string, LockTimeout> the limits of some environments, by name */
    private array $lockTimeouts = [];

    /**
     * The environments each rule is off in, by its name. Null is every one.
     *
     * @var array<string, list<?string>>
     */
    private array $off = [];

    /** @var list<string> the environments that are not production */
    private array $development = [];

    private function __construct()
    {
        $this->lockTimeout = new LockTimeout('2s');
        $this->accepted = new Acceptances();
    }

    /** A policy with every rule on, and nothing else yet. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Reads the file that a project keeps its policy in. Its folders start from the one the file is in.
     *
     * With `migrations.php` it reads `migrations.accepted.json` too, in the same folder, when it is there.
     *
     * It connects to nothing.
     *
     * @throws InvalidPolicyException when there is no such file, it returns anything else, or something
     *                                in it is missing or cannot be. And when the other one cannot be read
     */
    public static function load(string $path): self
    {
        // Before the file is read, since it can go to another folder.
        $file = File::isFile($path) ? File::realpath($path) : '';
        $policy = PhpFile::load($path, self::class, InvalidPolicyException::class);

        if ($policy->targets === []) {
            throw new InvalidPolicyException("{$path} says no server. targets() takes the oldest of each engine, such as mariadb: '12.3'.");
        }

        if ($policy->patterns === []) {
            throw new InvalidPolicyException("{$path} says no folder of migrations. folders() takes one or more, such as 'migrations'.");
        }

        $folder = Path::dirname($file);
        $policy->folders = new Folders($folder, ...$policy->patterns);
        $policy->accepted = Acceptances::load(Path::join($folder, Path::filename($file) . '.accepted.json'));

        return $policy;
    }

    /**
     * Adds the servers the project runs on: the oldest version of each engine.
     *
     * @param SchemaNames $schemas what `rep` is in `rep.users` on MariaDB: the prefix of a table, or a
     *                             database. The application has to read it the same way
     * @param UuidStorage $uuids   what a UUID column is on MariaDB: a `BINARY(16)`, or a `UUID`, its own
     *                             type. The application has to use the same
     *
     * @throws UnsupportedTargetException for a version that migrations do not run on
     */
    public function targets(?string $mariadb = null, ?string $pgsql = null, SchemaNames $schemas = SchemaNames::Prefix, UuidStorage $uuids = UuidStorage::Binary): self
    {
        try {
            if ($mariadb !== null) {
                $this->targets[Engine::MariaDB->value] = new Target(new MariaDbDialect($mariadb, $schemas, $uuids));
            }

            if ($pgsql !== null) {
                $this->targets[Engine::PostgreSQL->value] = new Target(new PostgresDialect($pgsql));
            }
        } catch (InvalidArgumentException $error) {
            // What sql-builder says names a class of its own, and not a server.
            throw new UnsupportedTargetException(Target::SERVERS . '.', previous: $error);
        }

        return $this;
    }

    /**
     * Adds folders of migrations, such as `migrations`, or `src/modules/*\/migrations`, where the one
     * `*` stands for the name of a module.
     *
     * @throws InvalidMigrationException when one has more than one `*`
     */
    public function folders(string $pattern, string ...$others): self
    {
        $this->patterns = [...$this->patterns, $pattern, ...Arr::values($others)];
        $this->folders = new Folders('.', ...$this->patterns);

        return $this;
    }

    /**
     * Adds schemas where PostgreSQL looks for a name that has none, in this order. A new table goes to
     * the first of them that is there.
     */
    public function searchPath(string $schema, string ...$others): self
    {
        $this->searchPath = [...$this->searchPath, $schema, ...Arr::values($others)];

        return $this;
    }

    /**
     * Says where the {@see History} is: the table `migrations_history` on MariaDB, and `history` in the
     * schema `migrations` on PostgreSQL, unless this changes it.
     *
     * @param string $name        what goes in the place of `migrations`, for two projects in one database
     * @param bool   $ownDatabase on MariaDB, whether the table is in a database of its own, named after
     *                            the application's: `app_migrations` for `app`
     *
     * @throws InvalidPolicyException for a name that is not lower-case letters, digits and `_`
     */
    public function history(string $name = 'migrations', bool $ownDatabase = false): self
    {
        // PostgreSQL would cut a longer one with no error, and the runner would then look for another table.
        if (!Regex::matches('/^[a-z][a-z0-9_]{0,55}$/D', $name)) {
            throw new InvalidPolicyException("The name of the history has lower-case letters, digits and _, starts with a letter, and has up to 56 of them; '{$name}' does not.");
        }

        $this->history = $name;
        $this->historyOwnDatabase = $ownDatabase;

        return $this;
    }

    /**
     * Says which version of the project's code runs, such as its commit, for the {@see History}. It can
     * come as `getenv()` gives it: false, or an empty string, is the same as nothing.
     */
    public function codeVersion(false|string|null $version): self
    {
        $version = Str::trim((string) $version);
        $this->codeVersion = $version === '' ? null : $version;

        return $this;
    }

    /**
     * Adds a connection. The function says where the user and the password are, and is called only when
     * a command uses the database.
     *
     * @param string                $name    what `--connection=` gives, or `default`
     * @param Closure(): Connection $connect
     *
     * @throws InvalidPolicyException when there is one with that name
     */
    public function connect(string $name, Closure $connect): self
    {
        if (Arr::hasKey($this->connections, $name)) {
            throw new InvalidPolicyException("There are two connections named '{$name}'.");
        }

        $this->connections[$name] = $connect;

        return $this;
    }

    /**
     * Says how long a statement waits for a lock before it gives up, such as `10s`, or `none` for no
     * limit. Without this it is 2 s.
     *
     * @throws InvalidPolicyException for a limit that is neither
     */
    public function lockTimeout(string $limit): self
    {
        $this->lockTimeout = self::limit($limit);

        return $this;
    }

    /**
     * Says it for one environment alone.
     *
     * @throws InvalidPolicyException for a limit that is neither seconds nor `none`
     */
    public function lockTimeoutIn(string $environment, string $limit): self
    {
        $this->lockTimeouts[$environment] = self::limit($limit);

        return $this;
    }

    /** Turns rules off in every environment. */
    public function turnOff(Rule $rule, Rule ...$others): self
    {
        foreach ([$rule, ...$others] as $rule) {
            $this->off[$rule->name][] = null;
        }

        return $this;
    }

    /** Turns rules off in one environment alone. */
    public function turnOffIn(string $environment, Rule $rule, Rule ...$others): self
    {
        foreach ([$rule, ...$others] as $rule) {
            $this->off[$rule->name][] = $environment;
        }

        return $this;
    }

    /**
     * Says which environments are for development, such as `local` and `ci`. Any other is production, where
     * `migrate`, `resolve` and `baseline` ask a person first, and `down` erases no data. So one that is
     * forgotten here costs a question or a refusal, and no more. One that should not be here can cost data.
     */
    public function development(string $environment, string ...$others): self
    {
        $this->development = [...$this->development, $environment, ...Arr::values($others)];

        return $this;
    }

    /**
     * Whether an environment is production, whatever its name is: each one is, but for those of
     * {@see Policy::development()}.
     */
    public function isProduction(string $environment): bool
    {
        return !Arr::contains($this->development, $environment);
    }

    /**
     * The rules that are off in an environment. With none given, the ones that are off in every one.
     *
     * @return list<Rule>
     */
    public function off(?string $environment = null): array
    {
        return Arr::values(Arr::filter(Rule::cases(), function (Rule $rule) use ($environment): bool {
            $environments = $this->off[$rule->name] ?? [];

            return Arr::contains($environments, null) || Arr::contains($environments, $environment);
        }));
    }

    /** How long a statement waits for a lock in an environment. */
    public function lockTimeoutFor(string $environment): LockTimeout
    {
        return $this->lockTimeouts[$environment] ?? $this->lockTimeout;
    }

    /**
     * The names of the connections.
     *
     * @return list<string>
     */
    public function connections(): array
    {
        return Arr::keys($this->connections);
    }

    /**
     * Connects to a database, with the function the project gave for that name.
     *
     * @throws InvalidPolicyException when there is no such connection, or the function gives anything else
     * @throws ConnectionException    when it fails, with the code alone. What the driver says, in the
     *                                previous exception, can name the user and the server
     */
    public function connection(string $name = 'default'): Connection
    {
        if (!Arr::hasKey($this->connections, $name)) {
            $names = Str::join($this->connections(), ', ');

            throw new InvalidPolicyException("The policy has no connection named '{$name}'. " . ($names === '' ? 'connect() adds one.' : "It has: {$names}."));
        }

        try {
            $connection = $this->connections[$name]();
        } catch (PDOException $error) {
            $code = Regex::matchOrNull('~^(?:SQLSTATE\[\w+\](?: \[\d+\]|: [^:]+: \d+)?|could not find driver)~', $error->getMessage())[0] ?? 'it gave no code';

            throw new ConnectionException("The connection '{$name}' failed: {$code}.", previous: $error);
        }

        if (!$connection instanceof Connection) {
            throw new InvalidPolicyException("The connection '{$name}' has to be a " . Connection::class . ', and is ' . get_debug_type($connection) . '.');
        }

        return $connection;
    }

    private static function limit(string $limit): LockTimeout
    {
        try {
            return new LockTimeout($limit);
        } catch (InvalidArgumentException $error) {
            throw new InvalidPolicyException($error->getMessage(), previous: $error);
        }
    }
}
