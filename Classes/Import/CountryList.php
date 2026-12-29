<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

/**
 * Finds countries and regions by name
 */
final class CountryList
{
    /** Other names of countries, without dots, and their ISO code */
    private const ALIASES = ['us' => 'usa', 'uk' => 'gbr', 'great britain' => 'gbr'];
    private const PARTS_OF_UNITED_KINGDOM = ['england', 'scotland', 'wales', 'northern ireland'];

    /**
     * @param array<string, int> $countries Uids by name, see {@see self::normalize()}
     * @param array<int, array<string, int>> $regions Uids by country and name in lower case
     * @param array<int, array<string, int>> $stateCodes Uids of regions by country and code or abbreviation without dots,
     *     only for countries where these are usual in names of places
     * @param list<int> $guessed Countries whose regions are recognized without the name of the country
     * @param array<string, true> $countryCodes Two letters
     */
    public function __construct(
        private readonly array $countries,
        private readonly array $regions,
        private readonly array $stateCodes = [],
        private readonly array $guessed = [],
        private readonly array $countryCodes = []
    ) {
    }

    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    public function findCountry(string $name): int
    {
        $name = self::normalize($name);
        $short = str_replace('.', '', $name);

        return $this->countries[$name]
            ?? $this->countries[self::ALIASES[$short] ?? (in_array($short, self::PARTS_OF_UNITED_KINGDOM, true) ? 'gbr' : $short)]
            ?? 0;
    }

    /**
     * England, Scotland, Wales and Northern Ireland are neither a country nor a region in the lists.
     */
    public function isPartOfUnitedKingdom(string $name): bool
    {
        return in_array(self::normalize($name), self::PARTS_OF_UNITED_KINGDOM, true);
    }

    public function findRegion(int $country, string $name): int
    {
        return $this->regions[$country][self::normalize($name)] ?? $this->stateCodes[$country][self::toCode($name)] ?? 0;
    }

    /**
     * Finds a region if the name of the country is missing.
     *
     * @return array{country:int, region:int}|null Null if there is none or if several countries have such a region
     */
    public function guessRegion(string $name, bool $withCodes): ?array
    {
        $found = [];
        foreach ($this->guessed as $country) {
            $region = $withCodes ? $this->findRegion($country, $name) : $this->regions[$country][self::normalize($name)] ?? 0;
            if ($region > 0) {
                $found[] = ['country' => $country, 'region' => $region];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Finds out whether codes like "CA" or "DE" mean states: they also stand for countries.
     *
     * @param iterable<string> $names Last parts of all places of a file
     */
    public function usesStateCodes(iterable $names): bool
    {
        $isUsed = false;
        foreach ($names as $name) {
            $code = self::toCode($name);
            $country = $this->findCountry($name);
            $region = $this->guessRegion($name, true);
            if ($country === 0 && $region === null && isset($this->countryCodes[$code])) {
                return false;
            }
            $isUsed = $isUsed
                || isset($this->stateCodes[$country])
                || ($country === 0 && $region !== null && isset($this->stateCodes[$region['country']]) && !isset($this->countryCodes[$code]));
        }

        return $isUsed;
    }

    /**
     * Returns whether the names of places in this country usually contain states.
     */
    public function hasStateCodes(int $country): bool
    {
        return isset($this->stateCodes[$country]);
    }

    private static function toCode(string $name): string
    {
        return str_replace('.', '', trim($name));
    }
}
