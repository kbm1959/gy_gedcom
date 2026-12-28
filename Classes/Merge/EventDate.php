<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Gedcom\DatePrecision;

/**
 * Date of an event as a range of years, so inexact dates can be compared, too
 */
final class EventDate
{
    /** Years an inexact date may be wrong */
    private const TOLERANCE = 5;
    private const OPEN = 9999;

    private function __construct(
        public readonly int $from,
        public readonly int $to,
        public readonly int $month,
        public readonly int $day
    ) {
    }

    /**
     * @param array<string, mixed> $fields Fields of a record
     * @param string $event Beginning of the names of the fields, for example "birth"
     */
    public static function create(array $fields, string $event): ?self
    {
        $year = (int)($fields[$event . '_year'] ?? 0);
        if ($year === 0) {
            return null;
        }
        $yearTwo = (int)($fields[$event . '_year_two'] ?? 0);

        return match (DatePrecision::tryFrom((int)($fields[$event . '_precision'] ?? 0)) ?? DatePrecision::Exactly) {
            DatePrecision::Exactly => new self($year, $year, (int)$fields[$event . '_month'], (int)$fields[$event . '_day']),
            DatePrecision::Before => new self(0, $year, 0, 0),
            DatePrecision::After => new self($year, self::OPEN, 0, 0),
            DatePrecision::Between, DatePrecision::Timespan => $yearTwo === 0
                ? new self($year - self::TOLERANCE, $year + self::TOLERANCE, 0, 0)
                : new self(min($year, $yearTwo), max($year, $yearTwo), 0, 0),
            default => new self($year - self::TOLERANCE, $year + self::TOLERANCE, 0, 0),
        };
    }

    /**
     * Returns the time in which somebody was born, seen from the baptism.
     */
    public function toBirth(): self
    {
        return new self(max(0, $this->from - 1), $this->to, 0, 0);
    }

    public function isDay(): bool
    {
        return $this->from === $this->to && $this->month > 0 && $this->day > 0;
    }

    public function compare(self $other): DateAgreement
    {
        if ($this->getGap($other) > 0) {
            return DateAgreement::Different;
        }
        if ($this->from !== $this->to || $other->from !== $other->to) {
            return DateAgreement::Possible;
        }
        $isSameMonth = $this->month === $other->month;
        $isSameDay = $this->day === $other->day;
        if ($this->month === 0 || $other->month === 0) {
            return DateAgreement::Year;
        }
        if ($this->day === 0 || $other->day === 0) {
            return $isSameMonth ? DateAgreement::Year : DateAgreement::OtherDay;
        }
        $isSwapped = $this->day === $other->month && $this->month === $other->day;

        return match (true) {
            $isSameMonth && $isSameDay => DateAgreement::Day,
            $isSameMonth, $isSameDay, $isSwapped => DateAgreement::AlmostDay,
            default => DateAgreement::OtherDay,
        };
    }

    public function isSameAs(self $other): bool
    {
        return $this->from === $other->from && $this->to === $other->to && $this->month === $other->month && $this->day === $other->day;
    }

    /**
     * Returns whether this date tells more than the other one without contradicting it.
     */
    public function isMoreExactThan(self $other): bool
    {
        if ($this->from < $other->from || $this->to > $other->to) {
            return false;
        }
        if ($this->to - $this->from < $other->to - $other->from) {
            return true;
        }

        return ($other->month === 0 && $this->month > 0)
            || ($other->month === $this->month && $other->day === 0 && $this->day > 0);
    }

    /**
     * Returns the smallest number of years between the two dates.
     */
    public function getGap(self $other): int
    {
        return max(0, $this->from - $other->to, $other->from - $this->to);
    }

    /**
     * Returns whether the range is small enough to say something.
     */
    public function isUseful(): bool
    {
        return $this->to - $this->from <= 3 * self::TOLERANCE;
    }
}
