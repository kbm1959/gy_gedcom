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

    public function __construct(private readonly ConnectionPool $connectionPool)
    {
    }

    public function load(): CountryList
    {
        $countries = $regions = [];
        $rows = $this->connectionPool->getConnectionForTable('static_countries')->select(
            ['uid', 'cn_iso_2', 'cn_iso_3', 'cn_short_local', 'cn_short_en', 'cn_official_name_local', 'cn_official_name_en'],
            'static_countries',
            ['deleted' => 0]
        );
        while ($row = $rows->fetchAssociative()) {
            $names = [$row['cn_short_local'], $row['cn_short_en'], $row['cn_official_name_local'], $row['cn_official_name_en'], $row['cn_iso_3']];
            foreach (self::LANGUAGES as $language) {
                $names[] = (string)\Locale::getDisplayRegion('-' . $row['cn_iso_2'], $language);
            }
            foreach ($names as $name) {
                $this->add($countries, (string)$name, (int)$row['uid']);
            }
        }

        $rows = $this->connectionPool->getConnectionForTable('static_country_zones')
            ->select(['uid', 'zn_country_uid', 'zn_country_iso_3', 'zn_name_local', 'zn_name_en'], 'static_country_zones', ['deleted' => 0]);
        while ($row = $rows->fetchAssociative()) {
            $country = (int)$row['zn_country_uid'] ?: ($countries[mb_strtolower((string)$row['zn_country_iso_3'])] ?? 0);
            $regions[$country] ??= [];
            $this->add($regions[$country], (string)$row['zn_name_local'], (int)$row['uid']);
            $this->add($regions[$country], (string)$row['zn_name_en'], (int)$row['uid']);
        }

        return new CountryList($countries, $regions);
    }

    /**
     * @param array<string, int> $names
     */
    private function add(array &$names, string $name, int $uid): void
    {
        $name = mb_strtolower(trim($name));
        if ($name !== '') {
            $names[$name] ??= $uid;
        }
    }
}
