<?php

declare(strict_types=1);

namespace Rak200\Migrations;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Rak200\Utils\Dt;
use Stringable;

/**
 * The version of a migration: the UTC time it was created, as 14 digits.
 *
 * As text, versions sort in the order of their times.
 *
 * @author rak200 <rak.ricardo@windowslive.com>
 */
final readonly class Version implements Stringable
{
    /**
     * Reads a version, and refuses what is not one.
     *
     * @param string $value the time as `YYYYMMDDhhmmss`, such as `20261216143000`
     *
     * @throws InvalidArgumentException when it is not 14 digits, or not a time that exists
     */
    public function __construct(
        /** The time, as the 14 digits it was given in. */
        public string $value
    ) {
        // The comparison refuses what createFromFormat() rolls over, such as a 30th of February. In
        // UTC, since another time zone also rolls over the hour its summer time skips.
        $time = DateTimeImmutable::createFromFormat('!YmdHis', $value, new DateTimeZone('UTC'));

        if ($time === false || $time->format('YmdHis') !== $value) {
            throw new InvalidArgumentException(
                "A version is a UTC time in 14 digits, such as 20261216143000; '{$value}' is not."
            );
        }
    }

    /**
     * The version of a migration made now, to run after another one, such as the newest of a project.
     *
     * It is a second after that one when its time has not come yet: two can be made in the same
     * second, and on machines whose clocks differ.
     */
    public static function next(?self $after = null): self
    {
        $now = Dt::now(new DateTimeZone('UTC'));
        $next = $after === null ? $now : Dt::addSeconds(Dt::parse("{$after->value} UTC", 'YmdHis e'), 1);

        return new self(Dt::format(Dt::max($now, $next), 'YmdHis'));
    }

    /** The 14 digits. */
    public function __toString(): string
    {
        return $this->value;
    }
}
