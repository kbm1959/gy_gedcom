<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\Genealogy\Service\TreeSettingsService;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Reads the setting "aliveMaxAge" of genealogy: the age up to which people count as living if their death is not known
 */
final class LivingAgeSetting
{
    private const NAME = 'aliveMaxAge';
    private const SITE_SETTING = 'Genealogy.aliveMaxAge';

    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly TreeSettingsService $treeSettingsService
    ) {
    }

    /**
     * The page TSconfig of the family tree takes precedence over the site, like on the website.
     *
     * @param int $folder Main folder of the family tree
     */
    public function get(int $folder): int
    {
        $settings = $this->treeSettingsService->applyTo([self::NAME => $this->getFromSite($folder)], [$folder]);

        return max(1, (int)$settings[self::NAME]);
    }

    private function getFromSite(int $folder): int
    {
        try {
            $sites = [$this->siteFinder->getSiteByPageId($folder)];
        } catch (SiteNotFoundException) {
            // Folders with people are usually outside of the page tree of the website.
            $sites = $this->siteFinder->getAllSites();
        }
        $values = [];
        foreach ($sites as $site) {
            $value = $site->getSettings()->get(self::SITE_SETTING);
            if (is_numeric($value)) {
                $values[] = (int)$value;
            }
        }

        // If several websites have different values, the highest one protects most people.
        return $values === [] ? ExportOptions::DEFAULT_LIVING_AGE : max($values);
    }
}
