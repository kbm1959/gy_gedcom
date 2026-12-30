<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Imaging\IconProvider\SvgIconProvider;
use TYPO3\CMS\Core\Imaging\IconProvider\SvgSpriteIconProvider;
use TYPO3\CMS\Core\Information\Typo3Version;

return [
    // The modules of TYPO3 13 have colored tiles, those of TYPO3 14 have lines with the colors of the backend.
    'gy-gedcom-module' => (new Typo3Version())->getMajorVersion() < 14 ? [
        'provider' => SvgIconProvider::class,
        'source' => 'EXT:gy_gedcom/Resources/Public/Icons/Extension.svg',
    ] : [
        'provider' => SvgSpriteIconProvider::class,
        'sprite' => 'EXT:gy_gedcom/Resources/Public/Icons/module.svg#icon',
    ],
];
