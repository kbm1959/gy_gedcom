<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\EventTypeService;

/**
 * Reads the types of the events from the page TSconfig
 */
final class EventTypeLoader
{
    public function __construct(private readonly EventTypeService $eventTypeService)
    {
    }

    /**
     * @param int $folder Main folder of the family tree, 0 for the types every new family tree has
     */
    public function load(int $folder): EventTypes
    {
        return new EventTypes([
            EventTypes::PERSON => $this->eventTypeService->getTypes($folder, EventTypeService::PERSON),
            EventTypes::COUPLE => $this->eventTypeService->getTypes($folder, EventTypeService::COUPLE),
        ]);
    }
}
