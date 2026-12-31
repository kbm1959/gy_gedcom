<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\EventTypeService;
use KBM\GyGedcom\Import\ImportPlanBuilder;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * Reads the types of the events from the page TSconfig
 */
final class EventTypeLoader
{
    public const TAG_LABELS = 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang_tags.xlf:';
    private const LANGUAGES = ['en', 'de'];

    public function __construct(private readonly EventTypeService $eventTypeService)
    {
    }

    /**
     * @param int $folder Main folder of the family tree, 0 for the types every new family tree has
     */
    public function load(int $folder): EventTypes
    {
        $tagLabels = [];
        foreach (array_unique(array_merge(...array_values(ImportPlanBuilder::EVENT_TAGS))) as $tag) {
            $tagLabels[$tag] = array_map(
                static fn (string $language): string => (string)LocalizationUtility::translate(self::TAG_LABELS . $tag, null, null, $language),
                self::LANGUAGES
            );
        }

        return new EventTypes([
            EventTypes::PERSON => $this->eventTypeService->getTypes($folder, EventTypeService::PERSON),
            EventTypes::COUPLE => $this->eventTypeService->getTypes($folder, EventTypeService::COUPLE),
        ], $tagLabels);
    }
}
