<?php

declare(strict_types=1);

namespace App\Shared\Utils;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

final class DateUtils
{
    public static function toAtom(DateTimeInterface $date): string
    {
        return $date->format(DateTimeInterface::ATOM);
    }

    public static function toAtomOrNull(?DateTimeInterface $date): ?string
    {
        return $date !== null ? self::toAtom($date) : null;
    }

    public static function addSeconds(DateTimeImmutable $date, int $seconds): DateTimeImmutable
    {
        return $date->add(new DateInterval(sprintf('PT%dS', $seconds)));
    }

    public static function subSeconds(DateTimeImmutable $date, int $seconds): DateTimeImmutable
    {
        return $date->sub(new DateInterval(sprintf('PT%dS', $seconds)));
    }

    public static function addHours(DateTimeImmutable $date, int $hours): DateTimeImmutable
    {
        return $date->add(new DateInterval(sprintf('PT%dH', $hours)));
    }

    public static function subHours(DateTimeImmutable $date, int $hours): DateTimeImmutable
    {
        return $date->sub(new DateInterval(sprintf('PT%dH', $hours)));
    }
}
