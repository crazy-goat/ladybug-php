<?php

declare(strict_types=1);

namespace Ladybug;

/**
 * liblbug reads a timestamp from text and ignores an offset in it: it takes the wall time as
 * UTC. So a date of another zone is converted before it is formatted.
 *
 * @internal
 */
final class Utc
{
    /**
     * The same instant with a wall time in UTC. The caller's object does not change, and no
     * method of a subclass is called: the result is a plain DateTime or DateTimeImmutable.
     */
    public static function of(\DateTimeInterface $value): \DateTimeInterface
    {
        static $utc = new \DateTimeZone('UTC');

        // Nothing to convert, and no userland method can answer for these two classes.
        if (($value::class === \DateTimeImmutable::class || $value::class === \DateTime::class)
            && $value->getOffset() === 0) {
            return $value;
        }

        return \DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
    }
}
