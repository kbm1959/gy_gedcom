<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\Genealogy\Domain\SourceDetails;
use KBM\Genealogy\Service\MediaListService;
use KBM\GyGedcom\Tree\FamilyTreeFinder;
use KBM\GyGedcom\Tree\PhotoLoader;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Saves the records of an import plan
 *
 * The records are written directly to the database, because the DataHandler of TYPO3 would need many minutes for a large
 * family tree. Therefore, the permissions are checked here. Call {@see self::write()} in a transaction.
 */
final class ImportWriter
{
    private const PREFIX = FamilyTreeFinder::TABLE_PREFIX;

    /** Columns with the text. Titles and suffixes have a long and a short form. */
    private const NAME_COLUMNS = [
        'surnames' => ['sn_name'],
        'givennames' => ['gn_name'],
        'titles' => ['title_long', 'title_short'],
        'namesuffixes' => ['name_suffix_long', 'name_suffix_short'],
        'denomination' => ['long_title'],
        'profession' => ['profession'],
    ];

    /** Columns for the details of a name, by table and key of the details */
    private const DETAIL_COLUMNS = [
        'surnames' => ['comment' => 'sn_comment', 'source' => 'sn_source'],
        'givennames' => ['comment' => 'gn_comment', 'source' => 'gn_source'],
        'titles' => ['long' => 'title_long', 'short' => 'title_short', 'comment' => 'title_comment', 'isNobility' => 'is_nobility'],
        'namesuffixes' => ['long' => 'name_suffix_long', 'short' => 'name_suffix_short', 'comment' => 'name_suffix_comment'],
        'denomination' => ['long' => 'long_title', 'short' => 'short_title', 'comment' => 'd_comment'],
        'profession' => ['comment' => 'p_comment'],
    ];

    /** Fields of a person that are stored in a table of their own. The field itself contains the number of records. */
    private const LINK_TABLES = [
        'first_name' => 'tx_genealogy_person_givennames_mm',
        'title' => 'tx_genealogy_person_titles_mm',
        'name_suffix' => 'tx_genealogy_person_namesuffixes_mm',
    ];

    private const REFERENCE_FIELDS = [
        'person' => [
            'birth_name', 'birth_name_source', 'birth_location', 'birth_source', 'baptism_location', 'baptism_source', 'death_location', 'death_source',
            'burial_location', 'burial_source', 'denomination', 'profession', 'city', 'mother', 'father',
        ],
        'marriage' => ['m_marriage_name', 'f_marriage_name', 'marriage_location', 'marriage_source', 'divorce_location', 'divorce_source', 'self', 'spouse'],
        'furtherrelation' => ['rself', 'relation'],
        'event' => ['event_location', 'event_source'],
        'furthername' => ['name_source'],
        'sourcedetail' => ['source'],
    ];
    /** Fields of a source next to its title, comment and link */
    public const SOURCE_DETAILS = ['author', 'publication', 'archive', 'call_number'];
    private const TEXT_FIELDS = [
        'person' => ['call_name', 'nickname', 'death_reason', 'comment', 'address', 'education', 'source_general', 'phone', 'mobile', 'email'],
        'marriage' => ['m_comment'],
        'furtherrelation' => ['r_comment'],
        'event' => ['comment'],
        'furthername' => ['comment'],
        'sourcedetail' => ['quote', 'source_link', 'comment'],
        'location' => ['lo_comment', 'location_link', 'latitude', 'longitude'],
        'source' => ['publication', 's_comment', 'source_link'],
    ];

    private Connection $connection;
    private int $now = 0;
    /** @var array<string, array<int|string, int>> Uids by table and key */
    private array $uids = [];
    /** @var array<string, array<int|string, int>> Uids of new records by table and key */
    private array $created = [];
    /** @var array<string, array{file:int, record:int}> Zip codes of the places in the file and of the records used for them */
    private array $zips = [];

    /**
     * @var array<string, array<int, int>> Last position of the source details by table (without prefix) and uid of the owner
     */
    private array $detailPositions = [];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly PhotoReferenceWriter $photoReferenceWriter
    ) {
    }

    /**
     * Returns the tables and fields the user is not allowed to write.
     *
     * @return list<string>
     */
    public function findMissingPermissions(ImportPlan $plan, BackendUserAuthentication $user): array
    {
        $events = array_merge(...array_map(static fn (RecordDraft $draft): array => $draft->events, [...array_values($plan->people), ...$plan->marriages]));
        $furtherNames = array_merge(...array_map(static fn (RecordDraft $draft): array => $draft->furtherNames, array_values($plan->people)));
        $sourceDetails = array_merge(
            array_column($plan->sourceDetails, 'draft'),
            ...array_map(static fn (RecordDraft $draft): array => $draft->sourceDetails, [...array_values($plan->people), ...$plan->marriages, ...$events, ...$furtherNames])
        );
        $fields = ['person' => [], 'marriage' => [], 'event' => [], 'furthername' => [], 'sourcedetail' => [], 'furtherrelation' => [], 'location' => [], 'source' => []];
        foreach (['person' => $plan->people, 'marriage' => $plan->marriages, 'event' => $events, 'furthername' => $furtherNames, 'sourcedetail' => $sourceDetails, 'furtherrelation' => $plan->relations, 'location' => $plan->places, 'source' => $plan->sources] as $table => $drafts) {
            foreach ($drafts as $draft) {
                $used = array_filter($draft->fields, static fn (int|string $value): bool => $value !== '' && $value !== 0);
                $fields[$table] += array_fill_keys([...array_keys($used), ...array_keys($draft->references)], true);
            }
            if ($drafts === []) {
                unset($fields[$table]);
            }
        }
        foreach (array_keys($plan->names) as $table) {
            $fields[$table] = array_fill_keys(self::NAME_COLUMNS[$table], true);
            foreach ($plan->nameDetails[$table] ?? [] as $details) {
                $fields[$table] += array_fill_keys(array_keys(array_filter($this->buildDetails($table, $details))), true);
            }
        }

        $photoFields = [];
        foreach ($plan->photos as $photos) {
            $photoFields += array_fill_keys(array_column($photos, 'field'), true);
        }
        $hasPosters = isset($photoFields[PhotoLoader::POSTER]);
        $fields['person'] += array_diff_key($photoFields, [PhotoLoader::POSTER => true]);

        $missing = $plan->photos === [] ? [] : array_values(array_filter(
            ['sys_file_reference', 'sys_file_metadata'],
            static fn (string $table): bool => !$user->check('tables_modify', $table)
        ));
        if ($hasPosters && !$user->check('non_exclude_fields', 'sys_file_reference:' . MediaListService::POSTER_FIELD)) {
            $missing[] = 'sys_file_reference:' . MediaListService::POSTER_FIELD;
        }
        foreach ($fields as $table => $fieldsOfTable) {
            $table = self::PREFIX . $table;
            if (!$user->check('tables_modify', $table)) {
                $missing[] = $table;
                continue;
            }
            foreach (array_keys($fieldsOfTable) as $field) {
                if (($GLOBALS['TCA'][$table]['columns'][$field]['exclude'] ?? false) && !$user->check('non_exclude_fields', $table . ':' . $field)) {
                    $missing[] = $table . ':' . $field;
                }
            }
        }

        return $missing;
    }

    /**
     * @param string $unknown Text for unknown parts of the label of a person
     * @param array<string, int> $files Uids of the saved photos by key of the plan
     * @param array<int|string, int> $knownPeople Uids of people who already exist and to whom new records may refer
     * @param array<string, array<int|string, int>> $positions Last position of the marriages and relations these people
     *     have, by table and key
     * @param array<int|string, int> $knownSources Uids of existing sources by key, even if the file tells more about them
     * @param bool $useSimilarPlaces Whether an existing place is used if it only tells more than the one in the file
     * @return array<string, array<int|string, int>> Uids of the new records by table and key. People have their
     *     identifier in the file as key.
     */
    public function write(
        ImportPlan $plan,
        int $folder,
        int $dataFolder,
        string $unknown,
        array $files = [],
        array $knownPeople = [],
        array $positions = [],
        array $knownSources = [],
        bool $useSimilarPlaces = false
    ): array
    {
        $this->connection = $this->connectionPool->getConnectionForTable(self::PREFIX . 'person');
        $this->now = $GLOBALS['EXEC_TIME'];
        $this->uids = ['person' => $knownPeople];
        $this->created = [];

        // Names and places refer to sources.
        $this->writeSources($plan->sources, $dataFolder, $knownSources);
        foreach ($plan->names as $table => $names) {
            $this->writeNames($table, array_map(strval(...), array_keys($names)), $dataFolder, $plan->nameDetails[$table] ?? []);
        }
        $this->writePlaces($plan->places, $dataFolder, $useSimilarPlaces);
        $this->writePeople($plan, $folder, $unknown, $files);
        $this->writeRelations('marriage', $plan->marriages, $dataFolder, 'self', 'spouse', $positions['marriage'] ?? []);
        $this->writeRelations('furtherrelation', $plan->relations, $dataFolder, 'rself', 'relation', $positions['furtherrelation'] ?? []);
        $this->detailPositions = array_map(
            fn (string $table): array => array_fill_keys($this->created[$table] ?? [], 0),
            array_combine(SourceDetails::OWNERS, SourceDetails::OWNERS)
        );
        foreach (['person' => $plan->people, 'marriage' => $plan->marriages] as $table => $owners) {
            foreach ($owners as $id => $owner) {
                $this->writeSourceDetails($table, $this->created[$table][$id], $owner, $dataFolder);
            }
        }
        $this->writeEvents('person', $plan->people, $dataFolder);
        $this->writeEvents('marriage', $plan->marriages, $dataFolder);
        $this->writeFurtherNames($plan->people, $dataFolder);
        foreach ($plan->events as $index => ['table' => $table, 'uid' => $uid, 'sorting' => $sorting, 'draft' => $event]) {
            $eventUid = $this->create('event', $dataFolder, 'known:' . $index, $this->buildRow('event', $event) + [$table => $uid, 'sorting' => $sorting]);
            $this->writeSourceDetails($table, $uid, $event, $dataFolder, ['event' => $eventUid]);
        }
        foreach ($plan->furtherNames as $index => ['uid' => $uid, 'sorting' => $sorting, 'draft' => $name]) {
            $nameUid = $this->create('furthername', $dataFolder, 'known:' . $index, $this->buildRow('furthername', $name) + ['person' => $uid, 'sorting' => $sorting]);
            $this->writeSourceDetails('person', $uid, $name, $dataFolder, ['furthername' => $nameUid]);
        }
        foreach ($plan->sourceDetails as $index => ['table' => $table, 'uid' => $uid, 'owner' => [$owner, $ownerUid], 'draft' => $detail, 'source' => $source]) {
            $row = $source > 0 ? [...$detail->fields, 'source' => $source] : $this->buildRow('sourcedetail', $detail);
            $this->create('sourcedetail', $dataFolder, 'known:' . $index, [
                ...$row,
                $table => $uid,
                $owner => $ownerUid,
                'sorting' => $this->getNextDetailPosition($owner, $ownerUid),
            ]);
        }

        return $this->created;
    }

    /**
     * Returns the uids of all records the last plan refers to, whether they are new or not.
     *
     * @return array<string, array<int|string, int>> By table and key
     */
    public function getUids(): array
    {
        return $this->uids;
    }

    /**
     * Uses existing names and creates the missing ones.
     *
     * @param list<string> $names
     * @param array<int|string, array<string, string|bool>> $details
     */
    private function writeNames(string $table, array $names, int $dataFolder, array $details): void
    {
        $columns = self::NAME_COLUMNS[$table];
        $rows = $this->fetch($table, $dataFolder);
        $existing = [];
        // The long form is more specific, so it takes precedence over the short one.
        foreach ($columns as $column) {
            foreach ($rows as $row) {
                $existing[trim((string)$row[$column])] ??= (int)$row['uid'];
            }
        }
        foreach ($names as $name) {
            $fields = $this->buildDetails($table, $details[$name] ?? []);
            $this->uids[$table][$name] = $this->findSameForms($rows, array_intersect_key($fields, array_fill_keys(['title_long', 'title_short', 'name_suffix_long', 'name_suffix_short', 'long_title', 'short_title'], true)))
                ?? $existing[$name]
                ?? $this->create($table, $dataFolder, $name, [...array_fill_keys($columns, $name), ...$fields]);
        }
    }

    /**
     * @param array<string, string|bool> $details
     * @return array<string, string|int> By column
     */
    private function buildDetails(string $table, array $details): array
    {
        $fields = [];
        foreach (self::DETAIL_COLUMNS[$table] as $key => $column) {
            if (isset($details[$key])) {
                $fields[$column] = match (true) {
                    // The uid is not known yet when the permissions are checked.
                    $key === 'source' => (string)($this->uids['source'][$details[$key]] ?? $details[$key]),
                    is_bool($details[$key]) => (int)$details[$key],
                    default => $details[$key],
                };
            }
        }

        return $fields;
    }

    /**
     * Returns the record with the same long and short form.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, string|int> $forms By column
     */
    private function findSameForms(array $rows, array $forms): ?int
    {
        foreach ($forms === [] ? [] : $rows as $row) {
            if (array_map(static fn (mixed $value): string => trim((string)$value), array_intersect_key($row, $forms)) == $forms) {
                return (int)$row['uid'];
            }
        }

        return null;
    }

    /**
     * Uses existing places and creates the missing ones.
     *
     * An existing place without zip code is also used for a place with zip code in the file: a city is one place, and its
     * zip codes belong to the addresses, see {@see getAddressZip()}.
     *
     * @param array<string, RecordDraft> $places
     */
    private function writePlaces(array $places, int $dataFolder, bool $useSimilar): void
    {
        $this->zips = $existing = $same = [];
        $rows = $this->fetch('location', $dataFolder);
        $getKey = static fn (array $row, int $zip): string => implode('|', [trim((string)$row['city']), $zip, (int)($row['country'] ?? 0), (int)($row['region'] ?? 0)]);
        $zips = array_map(intval(...), array_column($rows, 'zip', 'uid'));
        $getFields = static fn (array $row): string => implode("\n", array_map(
            static fn (string $field): string => trim((string)($row[$field] ?? '')) ?: '0',
            ['city', 'zip', 'country', 'region', 'latitude', 'longitude', 'lo_comment', 'location_link']
        ));
        foreach ($rows as $row) {
            $same[$getFields($row)] ??= (int)$row['uid'];
            $existing[$getKey($row, (int)$row['zip'])] ??= (int)$row['uid'];
        }
        foreach ($places as $key => $place) {
            $zip = (int)($place->fields['zip'] ?? 0);
            $uid = $same[$getFields($place->fields)]
                ?? $existing[$key]
                ?? $existing[$getKey($place->fields, 0)]
                ?? ($useSimilar ? $this->findSimilarPlace($rows, $place) : null);
            $this->zips[$key] = ['file' => $zip, 'record' => $uid === null ? $zip : $zips[$uid]];
            $this->uids['location'][$key] = $uid ?? $this->create('location', $dataFolder, $key, [
                ...$place->fields,
                'lo_source' => implode(',', $this->resolve($place, 'lo_source')),
            ]);
        }
    }

    /**
     * Returns the zip code the address of a person needs, because the place that was used for its city has another one.
     */
    public function getAddressZip(RecordDraft $person): string
    {
        $zips = $this->zips[$person->getKey('city')] ?? ['file' => 0, 'record' => 0];
        $zip = (string)($person->fields['address_zip'] ?? '') ?: (string)($zips['file'] ?: '');

        return $zip === (string)$zips['record'] ? '' : $zip;
    }

    /**
     * Returns the only place with this name whose zip code, country and region are the same or not known in the file. If
     * there is none, the place may also have no zip code, see {@see writePlaces()}.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function findSimilarPlace(array $rows, RecordDraft $place): ?int
    {
        $zip = (int)($place->fields['zip'] ?? 0);
        $similar = [];
        foreach ($rows as $row) {
            $isSimilar = trim((string)$row['city']) !== '' && trim((string)$row['city']) === $place->fields['city'];
            foreach (['country', 'region'] as $field) {
                $isSimilar = $isSimilar && in_array((int)($place->fields[$field] ?? 0), [0, (int)$row[$field]], true);
            }
            $hasSameZip = in_array($zip, [0, (int)$row['zip']], true);
            if ($isSimilar && ($hasSameZip || (int)$row['zip'] === 0)) {
                $similar[$hasSameZip ? 'same' : 'without'][] = (int)$row['uid'];
            }
        }
        $similar = $similar['same'] ?? $similar['without'] ?? [];

        return count($similar) === 1 ? $similar[0] : null;
    }

    /**
     * Uses an existing source if title and comment are the same, and if the file does not tell anything else about it.
     *
     * @param array<int|string, RecordDraft> $sources
     * @param array<int|string, int> $knownSources
     */
    private function writeSources(array $sources, int $dataFolder, array $knownSources): void
    {
        $getKey = static fn (array $row): string => trim((string)$row['source']) . "\n" . trim((string)($row['s_comment'] ?? ''));
        $existing = [];
        foreach ($this->fetch('source', $dataFolder) as $row) {
            $existing[$getKey($row)][] = $row;
        }
        foreach ($sources as $key => $source) {
            $uid = $knownSources[$key] ?? null;
            foreach ($uid === null ? $existing[$getKey($source->fields)] ?? [] : [] as $row) {
                $details = array_filter(array_intersect_key($source->fields, array_fill_keys(self::SOURCE_DETAILS, true)), static fn (int|string $text): bool => $text !== '');
                if (array_filter($details, static fn (int|string $text, string $field): bool => trim((string)$text) !== trim((string)($row[$field] ?? '')), ARRAY_FILTER_USE_BOTH) === []) {
                    $uid = (int)$row['uid'];
                    break;
                }
            }
            $this->uids['source'][$key] = $uid ?? $this->create('source', $dataFolder, (string)$key, $source->fields);
        }
    }

    /**
     * @param array<string, int> $files
     */
    private function writePeople(ImportPlan $plan, int $folder, string $unknown, array $files): void
    {
        $numbers = [];
        $photos = array_filter(array_map(
            static fn (array $photos): array => array_values(array_filter($photos, static fn (array $photo): bool => isset($files[$photo['media']]))),
            $plan->photos
        ));
        foreach ($photos as $id => $photosOfPerson) {
            $numbers[$id] = array_diff_key(array_count_values(array_column($photosOfPerson, 'field')), [PhotoLoader::POSTER => 0]);
        }
        // Both people have the marriage or relation in their list.
        foreach (['partners' => [$plan->marriages, 'self', 'spouse'], 'relation' => [$plan->relations, 'rself', 'relation']] as $field => [$drafts, $self, $other]) {
            foreach ($drafts as $draft) {
                foreach ([$draft->getKey($self), $draft->getKey($other)] as $id) {
                    $numbers[$id][$field] = ($numbers[$id][$field] ?? 0) + 1;
                }
            }
        }

        $links = [];
        foreach ($this->sortParentsFirst($plan->people) as $id) {
            $person = $plan->people[$id];
            $row = [...$this->buildRow('person', $person), 'address_zip' => $this->getAddressZip($person)];
            foreach (self::LINK_TABLES as $field => $table) {
                $row[$field] = count($this->resolve($person, $field));
            }
            $row['label_name'] = PersonLabel::build($person->getKey('birth_name'), implode(' ', $person->references['first_name']['keys'] ?? []), $person->fields, $unknown);
            $uid = $this->uids['person'][$id] = $this->create('person', $folder, (string)$id, [...$row, ...$numbers[$id] ?? []]);
            $this->photoReferenceWriter->write($this->connection, $uid, $folder, $photos[$id] ?? [], $files);

            foreach (self::LINK_TABLES as $field => $table) {
                foreach ($this->resolve($person, $field) as $index => $foreignUid) {
                    $links[$table][] = [$uid, $foreignUid, $index + 1];
                }
            }
        }
        foreach ($links as $table => $rows) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $this->connection->bulkInsert($table, $chunk, ['uid_local', 'uid_foreign', 'sorting']);
            }
        }
    }

    /**
     * @param list<RecordDraft> $drafts
     * @param array<int|string, int> $sorting Last position of each person
     */
    private function writeRelations(string $table, array $drafts, int $dataFolder, string $self, string $other, array $sorting): void
    {
        $order = [];
        foreach ($drafts as $index => $draft) {
            foreach ([$self, $other] as $field) {
                // Without a position in the file, the order of the file is kept.
                $order[$draft->getKey($field)][$index] = $draft->positions[$field] ?? PHP_INT_MAX;
            }
        }
        $positions = [];
        foreach ($order as $id => $indexes) {
            asort($indexes);
            $positions[$id] = array_flip(array_keys($indexes));
        }
        foreach ($drafts as $index => $draft) {
            $row = $this->buildRow($table, $draft);
            foreach ([$self, $other] as $field) {
                $id = $draft->getKey($field);
                $row['sorting_' . $field] = ($sorting[$id] ?? 0) + $positions[$id][$index] + 1;
            }
            $this->create($table, $dataFolder, (string)$index, $row);
        }
    }

    /**
     * @param string $table Table of the people or marriages the events belong to, also the field of the event
     * @param array<int|string, RecordDraft> $owners
     */
    private function writeEvents(string $table, array $owners, int $dataFolder): void
    {
        foreach ($owners as $id => $owner) {
            foreach ($owner->events as $index => $event) {
                $ownerUid = $this->created[$table][$id];
                $row = [$table => $ownerUid, 'sorting' => $index + 1];
                $uid = $this->create('event', $dataFolder, $table . ':' . $id . ':' . $index, $this->buildRow('event', $event) + $row);
                $this->writeSourceDetails($table, $ownerUid, $event, $dataFolder, ['event' => $uid]);
            }
        }
    }

    /**
     * @param array<int|string, RecordDraft> $people
     */
    private function writeFurtherNames(array $people, int $dataFolder): void
    {
        foreach ($people as $id => $person) {
            foreach ($person->furtherNames as $index => $name) {
                $personUid = $this->created['person'][$id];
                $row = ['person' => $personUid, 'sorting' => $index + 1];
                $uid = $this->create('furthername', $dataFolder, $id . ':' . $index, $this->buildRow('furthername', $name) + $row);
                $this->writeSourceDetails('person', $personUid, $name, $dataFolder, ['furthername' => $uid]);
            }
        }
    }

    /**
     * @param string $owner "person" or "marriage"
     * @param RecordDraft $record The person or marriage itself, or one of its events or further names
     * @param array<string, int> $columns Uid of the event or further name
     */
    private function writeSourceDetails(string $owner, int $ownerUid, RecordDraft $record, int $dataFolder, array $columns = []): void
    {
        foreach ($record->sourceDetails as $detail) {
            $position = $this->getNextDetailPosition($owner, $ownerUid);
            $this->create(
                'sourcedetail',
                $dataFolder,
                $owner . ':' . $ownerUid . ':' . $position,
                [...$this->buildRow('sourcedetail', $detail), ...$columns, $owner => $ownerUid, 'sorting' => $position]
            );
        }
    }

    /**
     * People and marriages that already existed may have source details.
     */
    private function getNextDetailPosition(string $owner, int $ownerUid): int
    {
        $this->detailPositions[$owner][$ownerUid] ??= (int)$this->connection->executeQuery(
            'SELECT MAX(sorting) FROM ' . $this->connection->quoteIdentifier(SourceDetails::TABLE) . ' WHERE ' . $this->connection->quoteIdentifier($owner) . ' = ? AND deleted = 0',
            [$ownerUid]
        )->fetchOne();

        return ++$this->detailPositions[$owner][$ownerUid];
    }

    /**
     * @return array<string, int|string>
     */
    private function buildRow(string $table, RecordDraft $draft): array
    {
        $row = [...array_fill_keys(self::REFERENCE_FIELDS[$table], ''), ...$draft->fields];
        if ($draft->events !== []) {
            $row['events'] = count($draft->events);
        }
        if ($draft->furtherNames !== []) {
            $row['further_names'] = count($draft->furtherNames);
        }
        $detailCount = $draft->countSourceDetails();
        if ($detailCount > 0 && in_array($table, SourceDetails::OWNERS, true)) {
            $row[SourceDetails::FIELD] = $detailCount;
        }
        foreach (self::REFERENCE_FIELDS[$table] as $field) {
            $row[$field] = implode(',', $this->resolve($draft, $field));
        }

        return $row;
    }

    /**
     * @return list<int>
     */
    private function resolve(RecordDraft $draft, string $field): array
    {
        $reference = $draft->references[$field] ?? null;
        if ($reference === null) {
            return [];
        }

        // Two names of a person may be the same record, for example the long and the short form of a title.
        return array_values(array_unique(array_map(fn (string $key): int => $this->uids[$reference['table']][$key], $reference['keys'])));
    }

    /**
     * Orders the people so that parents get their uid before their children need it.
     *
     * @param array<int|string, RecordDraft> $people
     * @return list<int|string>
     */
    private function sortParentsFirst(array $people): array
    {
        $sorted = [];
        foreach (array_keys($people) as $id) {
            $path = [$id];
            while ($path !== []) {
                $current = $path[count($path) - 1];
                $next = null;
                foreach (['father', 'mother'] as $role) {
                    $parent = $people[$current]->getKey($role);
                    if (isset($people[$parent]) && !isset($sorted[$parent])) {
                        $next = $parent;
                        break;
                    }
                }
                if ($next === null) {
                    $sorted[$current] = true;
                    array_pop($path);
                } elseif (in_array($next, array_map(strval(...), $path), true)) {
                    throw new \RuntimeException('A person is their own ancestor.', 1798400002);
                } else {
                    $path[] = $next;
                }
            }
        }

        return array_keys($sorted);
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function create(string $table, int $pid, string $key, array $fields): int
    {
        $this->connection->insert(self::PREFIX . $table, [
            ...array_fill_keys(self::TEXT_FIELDS[$table] ?? [], ''),
            ...$fields,
            'pid' => $pid,
            'crdate' => $this->now,
            'tstamp' => $this->now,
            'sys_language_uid' => 0,
        ]);

        return $this->created[$table][$key] = (int)$this->connection->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetch(string $table, int $folder): array
    {
        return $this->connection
            ->select(['*'], self::PREFIX . $table, ['pid' => $folder, 'deleted' => 0, 'hidden' => 0, 'sys_language_uid' => 0], [], ['uid' => 'ASC'])
            ->fetchAllAssociative();
    }
}
