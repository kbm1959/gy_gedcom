<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'GEDCOM for Genealogical Table',
    'description' => 'Import, export and merge GEDCOM files for the family trees of the extension genealogy',
    'category' => 'module',
    'author' => 'Karl Benedikt Molter',
    'state' => 'stable',
    'version' => '1.1.0',
    'constraints' => [
        'depends' => [
            'php' => '8.2.0-8.5.99',
            'typo3' => '13.4.0-14.3.99',
            'genealogy' => '1.0.0-1.99.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
