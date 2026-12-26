<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Utils\Regex;
use Rak200\Utils\Str;

use function intdiv;

/**
 * A run that is going on, as the server shows it to another session.
 *
 * @internal
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Run
{
    /** Takes what the server shows. */
    public function __construct(
        /** The number of its session on the server. */
        public int $session,
        /** Its user on the server, or null when the server does not say it to this one. */
        public ?string $user = null,
        /** Where it runs, or null when the server does not say. */
        public ?string $host = null,
        /** Whether the server shows what it executes. It does to the same user, and to an administrator. */
        public bool $isShown = false,
        /** The statement of a migration that it executes now, or null when it executes none. */
        public ?string $sql = null,
        /** What the server tells that statement from the next one by. */
        public ?string $statement = null,
        /** How many seconds ago it began, by the server's clock. */
        public float $seconds = 0.0,
        /** Whether it waits for a lock, as far as the server shows. */
        public bool $waits = false
    ) {}

    /** Whose it is, for a person. */
    public function owner(): string
    {
        $host = $this->host === null ? '' : " from {$this->host}";

        return $this->user === null
            ? "another user of the server{$host}, in session {$this->session}"
            : "{$this->user}{$host}, in session {$this->session}";
    }

    /** How long its statement has taken, for a person. */
    public function time(): string
    {
        $seconds = (int) $this->seconds;

        return $seconds < 120 ? "{$seconds} s" : intdiv($seconds, 60) . ' min';
    }

    /** The start of its statement, on one line, for a person. */
    public function summary(): string
    {
        return Printable::text(Str::trunc(Str::trim(Regex::replace('~\s+~', ' ', (string) $this->sql)), 100));
    }
}
