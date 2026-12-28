<?php

declare(strict_types=1);

use KBM\GyGedcom\Controller\ExportController;
use KBM\GyGedcom\Controller\ImportController;
use KBM\GyGedcom\Controller\MergeController;

return [
    'gy_gedcom' => [
        'parent' => 'web',
        'access' => 'user',
        'path' => '/module/web/gy-gedcom',
        'iconIdentifier' => 'gy-gedcom-module',
        'labels' => 'LLL:EXT:gy_gedcom/Resources/Private/Language/locallang_mod.xlf',
        'routes' => [
            '_default' => [
                'target' => ExportController::class . '::indexAction',
            ],
            'download' => [
                'path' => '/download',
                'methods' => ['POST'],
                'target' => ExportController::class . '::downloadAction',
            ],
            'import' => [
                'path' => '/import',
                'methods' => ['GET'],
                'target' => ImportController::class . '::indexAction',
            ],
            'check' => [
                'path' => '/check',
                'methods' => ['POST'],
                'target' => ImportController::class . '::checkAction',
            ],
            'run' => [
                'path' => '/run',
                'methods' => ['POST'],
                'target' => ImportController::class . '::importAction',
            ],
            'compare' => [
                'path' => '/compare',
                'methods' => ['GET', 'POST'],
                'target' => MergeController::class . '::compareAction',
            ],
            'decide' => [
                'path' => '/decide',
                'methods' => ['POST'],
                'target' => MergeController::class . '::decideAction',
            ],
            'merge' => [
                'path' => '/merge',
                'methods' => ['POST'],
                'target' => MergeController::class . '::mergeAction',
            ],
            'photo' => [
                'path' => '/photo',
                'methods' => ['GET'],
                'target' => MergeController::class . '::photoAction',
            ],
            'discard' => [
                'path' => '/discard',
                'methods' => ['POST'],
                'target' => MergeController::class . '::discardAction',
            ],
            'history' => [
                'path' => '/history',
                'methods' => ['GET'],
                'target' => ImportController::class . '::historyAction',
            ],
            'show' => [
                'path' => '/show',
                'methods' => ['GET'],
                'target' => ImportController::class . '::showAction',
            ],
            'undo' => [
                'path' => '/undo',
                'methods' => ['POST'],
                'target' => ImportController::class . '::undoAction',
            ],
        ],
    ],
];
