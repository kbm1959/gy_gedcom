<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'GEDCOM for Genealogical Table',
    'description' => 'Backend module to import and export GEDCOM files for the extension genealogy',
    'category' => 'module',
    'author' => 'Karl Molter',
    'state' => 'experimental',
    'version' => '0.7.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.3.99',
            'genealogy' => '',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
