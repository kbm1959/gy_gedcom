<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use KBM\Genealogy\Service\NameTypeService;

/**
 * Reads the types of the further names from the page TSconfig
 */
final class NameTypeLoader
{
    public function __construct(private readonly NameTypeService $nameTypeService)
    {
    }

    /**
     * @param int $folder Main folder of the family tree, 0 for the types every new family tree has
     */
    public function load(int $folder): NameTypes
    {
        return new NameTypes($this->nameTypeService->getTypes($folder));
    }
}
