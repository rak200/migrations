<?php

declare(strict_types=1);

/**
 * A run in a process of its own, for the tests that stop one. It takes the lock and applies a migration, as
 * a runner does: with a row in the history, and tried again when it gives up. With no migration it has the
 * lock, and does nothing.
 *
 * php runner.php <dsn> <user> <limit> [<migration>]
 */

use Rak200\Migrations\Connection;
use Rak200\Migrations\Database;
use Rak200\Migrations\Direction;
use Rak200\Migrations\History;
use Rak200\Migrations\LockTimeout;
use Rak200\Migrations\MigrationFile;
use Rak200\Migrations\Plan;
use Rak200\Migrations\Policy;
use Rak200\Migrations\RecordedMigration;
use Rak200\Migrations\Retries;
use Rak200\Migrations\Rule;
use Rak200\Migrations\RunLock;

require __DIR__ . '/../../vendor/autoload.php';

/** @var list<string> $typed */
$typed = $_SERVER['argv'];
[, $dsn, $user, $limit] = $typed;

$policy = Policy::create()->targets('12.3', '18')->turnOff(Rule::RightDatabase);
$database = new Database(new Connection(new PDO($dsn, $user, (string) getenv('TEST_DATABASE_PASSWORD')), 'test'), $policy, new LockTimeout($limit));
$history = new History($database, $policy);
$retries = new Retries($database, static function (string $text): void {
    echo $text;
});

new RunLock($database, $policy)->take();
$history->create();
echo "It has the lock.\n";

if (!isset($typed[4])) {
    fgets(STDIN);

    exit;
}

$migration = new Plan($database->target, [new MigrationFile($typed[4])])->migrations[0];
$recorded = RecordedMigration::fromPlan($migration);
$start = static fn (): int => $history->start($migration->file, Direction::Up, 1, $recorded);
$id = $migration->inTransaction ? null : $start();

try {
    if ($id === null) {
        $retries->transaction(static function () use ($start, $recorded, $database, $history): void {
            $id = $start();

            foreach ($recorded->statements() as $statement) {
                $database->execute($statement);
            }

            $history->finish($id, count($recorded->statements()), 0);
        });
    } else {
        foreach ($recorded->statements() as $statement) {
            $retries->statement($statement);
        }

        $history->finish($id, count($recorded->statements()), 0);
    }
} catch (PDOException $error) {
    $history->finish($id ?? $start(), 0, 0, $error);
    echo "It failed.\n";

    exit(1);
}

echo "It is done.\n";
