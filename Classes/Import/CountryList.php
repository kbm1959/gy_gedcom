<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

/**
 * Finds countries and regions by name
 */
final class CountryList
{
    /**
     * @param array<string, int> $countries Uids by name, see {@see self::normalize()}
     * @param array<int, array<string, int>> $regions Uids by country and name in lower case
     */
    public function __construct(private readonly array $countries, private readonly array $regions)
    {
    }

    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    public function findCountry(string $name): int
    {
        return $this->countries[self::normalize($name)] ?? 0;
    }

    public function findRegion(int $country, string $name): int
    {
        return $this->regions[$country][self::normalize($name)] ?? 0;
    }
}
