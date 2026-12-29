<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Reads the countries and regions of the extension static_info_tables
 */
final class CountryListLoader
{
    /** Languages in which country names are recognized, besides the language of the country */
    private const LANGUAGES = ['de', 'en'];
    /** Countries whose places are often written with the code of the state, for example "Dallas, TX" */
    private const COUNTRIES_WITH_CODES = ['US', 'CA'];
    /** Countries whose regions are recognized without the name of the country */
    private const GUESSED_COUNTRIES = ['US', 'CA', 'DE', 'AT', 'CH'];
    /** Older abbreviations of states */
    private const ABBREVIATIONS = [
        'US' => [
            'Ala' => 'AL', 'Ariz' => 'AZ', 'Ark' => 'AR', 'Calif' => 'CA', 'Colo' => 'CO', 'Conn' => 'CT', 'Del' => 'DE', 'Fla' => 'FL', 'Ill' => 'IL', 'Ind' => 'IN',
            'Kans' => 'KS', 'Mass' => 'MA', 'Mich' => 'MI', 'Minn' => 'MN', 'Mo' => 'MO', 'Mont' => 'MT', 'Nebr' => 'NE', 'Nev' => 'NV', 'Okla' => 'OK', 'Ore' => 'OR',
            'Penn' => 'PA', 'Penna' => 'PA', 'Pa' => 'PA', 'Tenn' => 'TN', 'Tex' => 'TX', 'Va' => 'VA', 'Vt' => 'VT', 'Wash' => 'WA', 'Wis' => 'WI', 'Wyo' => 'WY',
        ],
        'CA' => ['Ont' => 'ON', 'Que' => 'QC', 'Man' => 'MB', 'Sask' => 'SK', 'Alta' => 'AB', 'NL' => 'NF'],
    ];

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    public function load(): CountryList
    {
        $countries = $regions = $otherNames = $otherRegionNames = $stateCodes = $isoCodes = [];
        $rows = $this->connectionPool->getConnectionForTable('static_countries')->select(
            ['uid', 'cn_iso_2', 'cn_iso_3', 'cn_short_local', 'cn_short_en', 'cn_official_name_local', 'cn_official_name_en'],
            'static_countries',
            ['deleted' => 0]
        );
        while ($row = $rows->fetchAssociative()) {
            // The export uses this name, so it takes precedence over all other names.
            $this->add($countries, (string)$row['cn_short_local'], (int)$row['uid']);
            $isoCodes[(int)$row['uid']] = (string)$row['cn_iso_2'];
            $names = [$row['cn_short_en'], $row['cn_official_name_local'], $row['cn_official_name_en'], $row['cn_iso_3']];
            foreach (self::LANGUAGES as $language) {
                $names[] = (string)\Locale::getDisplayRegion('-' . $row['cn_iso_2'], $language);
            }
            foreach ($names as $name) {
                $this->add($otherNames, (string)$name, (int)$row['uid']);
            }
        }
        $countries += $otherNames;

        $rows = $this->connectionPool->getConnectionForTable('static_country_zones')
            ->select(['uid', 'zn_country_uid', 'zn_country_iso_3', 'zn_code', 'zn_name_local', 'zn_name_en'], 'static_country_zones', ['deleted' => 0]);
        while ($row = $rows->fetchAssociative()) {
            $country = (int)$row['zn_country_uid'] ?: ($countries[mb_strtolower((string)$row['zn_country_iso_3'])] ?? 0);
            $regions[$country] ??= [];
            $this->add($regions[$country], (string)$row['zn_name_local'], (int)$row['uid']);
            if (in_array($isoCodes[$country] ?? '', self::COUNTRIES_WITH_CODES, true)) {
                $stateCodes[$country][(string)$row['zn_code']] = (int)$row['uid'];
            }
            $otherRegionNames[$country] ??= [];
            $this->add($otherRegionNames[$country], (string)$row['zn_name_en'], (int)$row['uid']);
        }
        foreach ($otherRegionNames as $country => $names) {
            $regions[$country] += $names;
        }

        foreach ($stateCodes as $country => $codes) {
            foreach (self::ABBREVIATIONS[$isoCodes[$country]] as $abbreviation => $code) {
                if (isset($codes[$code])) {
                    $stateCodes[$country][$abbreviation] ??= $codes[$code];
                }
            }
        }

        return new CountryList(
            $countries,
            $regions,
            $stateCodes,
            array_keys(array_intersect($isoCodes, self::GUESSED_COUNTRIES)),
            array_fill_keys(array_filter($isoCodes), true)
        );
    }

    /**
     * @param array<string, int> $names
     */
    private function add(array &$names, string $name, int $uid): void
    {
        $name = CountryList::normalize($name);
        if ($name !== '') {
            $names[$name] ??= $uid;
        }
    }
}
