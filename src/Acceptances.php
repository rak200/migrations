<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Migrations\Exception\InvalidPolicyException;
use Rak200\Migrations\Exception\RefusedException;
use Rak200\SqlBuilder\Prepared\PreparedStatement;
use Rak200\Utils\Arr;
use Rak200\Utils\Exception\FilesystemException;
use Rak200\Utils\Exception\MalformedJsonException;
use Rak200\Utils\File;
use Rak200\Utils\Iter;
use Rak200\Utils\Json;
use Rak200\Utils\Str;

/**
 * Which SQL a project accepts in the place of what ran, such as what a new release of rak200/sql-builder
 * writes for a migration that nobody edited.
 *
 * It is in a file beside the policy file, tracked with the code. So a difference is accepted once, where a
 * person reviews it, and each database goes on with it. None of them is changed for that.
 *
 * @phpstan-type Entry array{migration: string, server: string, ran: list<string>, now: list<string>, checksums: array{ran: string, now: string}}
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Acceptances
{
    /** The form of the file. A release that writes another has to go on reading this one. */
    private const int FORMAT = 1;

    /**
     * For each checksum but one of those that do the same, another of them.
     *
     * @var array<string, string>
     */
    private array $links;

    /**
     * Takes what is in the file. With none given, nothing is accepted.
     *
     * @param list<Entry> $entries
     */
    public function __construct(
        /** The file, which is only there once something is accepted. */
        public string $path = 'migrations.accepted.json',
        private array $entries = []
    ) {
        $links = [];

        foreach ($entries as $entry) {
            $ran = self::first($links, $entry['checksums']['ran']);
            $now = self::first($links, $entry['checksums']['now']);

            // What did the same as one of them does the same as the other.
            if ($ran !== $now) {
                $links[$now] = $ran;
            }
        }

        $this->links = $links;
    }

    /**
     * Reads the file. When it is not there, nothing is accepted.
     *
     * @throws InvalidPolicyException when it is not as {@see self::write()} leaves it, such as after a merge
     */
    public static function load(string $path): self
    {
        if (!File::exists($path)) {
            return new self($path);
        }

        try {
            $record = Json::decode(File::read($path));
        } catch (MalformedJsonException $error) {
            throw new InvalidPolicyException("{$path} is not JSON, or is not whole. After a merge it can have the marks of git in it. It takes the entries of both sides.", previous: $error);
        }

        if (!self::isRead($record)) {
            throw new InvalidPolicyException("{$path} is in a form that this release of rak200/migrations does not read. A newer one may.");
        }

        return new self($path, $record['accepted']);
    }

    /** Whether the project accepts what a file gives now in the place of what ran. */
    public function has(Difference $difference): bool
    {
        return $difference->rendered !== null && $this->isSame($difference->recorded->checksum, $difference->rendered->checksum);
    }

    /**
     * Whether two migrations do the same, by the checksums of their SQL: it is the same SQL, or the project
     * accepts one in the place of the other. With a third one accepted in the place of either, so it is for all
     * three.
     */
    public function isSame(string $checksum, string $other): bool
    {
        return self::first($this->links, $checksum) === self::first($this->links, $other);
    }

    /**
     * The same with more of them, which are not in the file before {@see self::write()}.
     *
     * @throws RefusedException for one whose file was edited since it ran, cannot be rendered now, or does not
     *                          give the same SQL twice
     */
    public function with(Difference ...$differences): self
    {
        $entries = $this->entries;

        foreach ($differences as $difference) {
            if (!$difference->isAcceptable()) {
                throw new RefusedException("Only what changed outside the file can be accepted, and this did not:\n\n{$difference}");
            }

            // With a random value in it, what is accepted would never come again.
            if ($difference->recorded->compare($difference->file)?->rendered?->checksum !== $difference->rendered->checksum) {
                throw new RefusedException("{$difference->file->path} did not give the same SQL twice, so nothing was accepted. Where it has a random value, write in its place the one that ran.");
            }

            $entries[] = [
                'migration' => Printable::name($difference->file),
                'server' => $difference->recorded->target->engine->value,
                'ran' => self::written($difference->ran),
                'now' => self::written($difference->now),
                'checksums' => ['ran' => $difference->recorded->checksum, 'now' => $difference->rendered->checksum],
            ];
        }

        // By the migration, so that two branches that accept the same write the same.
        return new self($this->path, Arr::sortBy($entries, static fn (array $entry): array => [$entry['migration'], $entry['server']]));
    }

    /**
     * Writes the file, with all that is accepted.
     *
     * @throws FilesystemException when it cannot be written, such as in a folder that is read only
     */
    public function write(): void
    {
        File::write($this->path, Json::encode(['format' => self::FORMAT, 'accepted' => $this->entries], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * The one that stands for all that do the same as a checksum.
     *
     * @param array<string, string> $links
     */
    private static function first(array $links, string $checksum): string
    {
        while (isset($links[$checksum])) {
            $checksum = $links[$checksum];
        }

        return $checksum;
    }

    /**
     * The SQL of some statements, for who reviews the file. The values that they bind are not there: the file is
     * tracked, and a migration can take one from somewhere that is not.
     *
     * @param list<PreparedStatement> $statements
     *
     * @return list<string>
     */
    private static function written(array $statements): array
    {
        return Arr::map($statements, static fn (PreparedStatement $statement): string => Printable::text($statement->sql));
    }

    /**
     * Whether it is what this release writes, as far as it needs it.
     *
     * @phpstan-assert-if-true array{accepted: list<Entry>} $record
     */
    private static function isRead(mixed $record): bool
    {
        return Arr::is($record)
            && ($record['format'] ?? null) === self::FORMAT
            && Arr::isList($record['accepted'] ?? null)
            && Iter::every($record['accepted'], static fn (mixed $entry): bool => Arr::is($entry)
                && Iter::every(['migration', 'server', 'checksums.ran', 'checksums.now'], static fn (string $path): bool => Str::is(Arr::getOrNull($entry, $path))));
    }
}
