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
use Rak200\SqlBuilder\Dialect\Postgres\PostgresDialect;
use Rak200\Utils\Arr;
use Rak200\Utils\File;
use Rak200\Utils\Path;
use Rak200\Utils\Regex;
use Rak200\Utils\Str;

use function get_debug_type;

/**
 * What a project decides of its migrations: the servers, the folders, the connections and the rules
 * that are off.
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

    /** @var list<string> */
    private array $patterns = [];

    /** @var array<string, Closure(): mixed> */
    private array $connections = [];

    /**
     * The environments each rule is off in, by its name. Null is every one.
     *
     * @var array<string, list<?string>>
     */
    private array $off = [];

    private function __construct() {}

    /** A policy with every rule on, and nothing else yet. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Reads the file that a project keeps its policy in. Its folders start from the one the file is in.
     *
     * It connects to nothing.
     *
     * @throws InvalidPolicyException when there is no such file, it returns anything else, or something
     *                                in it is missing or cannot be
     */
    public static function load(string $path): self
    {
        $policy = PhpFile::load($path, self::class, InvalidPolicyException::class);

        if ($policy->targets === []) {
            throw new InvalidPolicyException("{$path} says no server. targets() takes the oldest of each engine, such as mariadb: '12.3'.");
        }

        if ($policy->patterns === []) {
            throw new InvalidPolicyException("{$path} says no folder of migrations. folders() takes one or more, such as 'migrations'.");
        }

        $policy->folders = new Folders(Path::dirname(File::realpath($path)), ...$policy->patterns);

        return $policy;
    }

    /**
     * Adds the servers the project runs on: the oldest version of each engine.
     *
     * @param SchemaNames $schemas what `rep` is in `rep.users` on MariaDB: the prefix of a table, or a
     *                             database. The application has to read it the same way
     *
     * @throws UnsupportedTargetException for a version that migrations do not run on
     */
    public function targets(?string $mariadb = null, ?string $pgsql = null, SchemaNames $schemas = SchemaNames::Prefix): self
    {
        try {
            if ($mariadb !== null) {
                $this->targets[Engine::MariaDB->value] = new Target(new MariaDbDialect($mariadb, $schemas));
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
            $names = Str::join(Arr::keys($this->connections), ', ');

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
}
