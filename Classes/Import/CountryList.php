<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

/**
 * Finds countries and regions by name
 */
final class CountryList
{
    /**
     * @param array<string, int> $countries Uids by name in lower case
     * @param array<int, array<string, int>> $regions Uids by country and name in lower case
     */
    public function __construct(private readonly array $countries, private readonly array $regions)
    {
    }

    public function findCountry(string $name): int
    {
        return $this->countries[mb_strtolower(trim($name))] ?? 0;
    }

    public function findRegion(int $country, string $name): int
    {
        return $this->regions[$country][mb_strtolower(trim($name))] ?? 0;
    }
}
