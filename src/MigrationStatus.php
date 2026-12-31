<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use Rak200\Utils\Arr;
use Rak200\Utils\Dt;
use Rak200\Utils\Str;
use Stringable;

/**
 * A migration in a {@see Status}: where it stands, and why a run would stop at it.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class MigrationStatus implements Stringable
{
    /** Takes what the comparison found. */
    public function __construct(
        /** Where it stands. */
        public Standing $standing,
        /** Which one it is, for people, such as `blog/20261216143000_add_plan_to_users`. */
        public string $name,
        /** Its file, or null when it has none here. */
        public ?MigrationFile $file,
        /** Its last attempt on the database, or null when there was none. */
        public ?Attempt $attempt,
        /** Why no run goes on because of it, or null when it stops none. */
        public ?string $error = null,
        /**
         * How what its file gives now is not what ran, or null when it is the same. The project accepts that of
         * one that is applied.
         */
        public ?Difference $difference = null
    ) {}

    /**
     * The line of it that `status` prints: where it stands, when its last attempt began, its name, and what
     * else there is to say of that attempt.
     */
    public function __toString(): string
    {
        $attempt = $this->attempt;
        $time = $attempt === null ? '' : Dt::format($attempt->startedAt, 'Y-m-d H:i') . ' UTC';

        $notes = match (true) {
            // With baseline, a person said that it never ran.
            $attempt === null, Arr::contains($attempt->flags, Attempt::BASELINED) => [],
            $attempt->state === State::Failed => [
                ($attempt->direction === Direction::Up ? 'failed' : 'undoing it failed')
                . ($attempt->errorCode === null ? '' : ', with the error ' . Printable::line($attempt->errorCode)),
            ],
            $attempt->direction === Direction::Up => [],
            default => [$attempt->isHalfway() ? 'undoing it' : 'undone'],
        };

        // Each of these flags is the verb that a person typed.
        foreach ([Attempt::RESOLVED, Attempt::BASELINED] as $verb) {
            if ($attempt !== null && Arr::contains($attempt->flags, $verb)) {
                $notes[] = "recorded by {$verb}";
            }
        }

        if ($this->standing === Standing::Applied && $this->difference !== null) {
            $notes[] = 'other SQL now, accepted';
        }

        return Str::padEnd($this->standing->value, 9) . Str::padEnd($time, 22) . $this->name . ($notes === [] ? '' : ' (' . Str::join($notes, ', ') . ')');
    }
}
