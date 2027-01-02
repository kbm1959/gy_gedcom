<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

/**
 * All data of a family tree as database rows with their uid as key
 *
 * @phpstan-type Row array<string, mixed>
 * @phpstan-import-type Photo from PhotoLoader
 * @phpstan-import-type PhotoFile from PhotoLoader
 * @phpstan-type NameDetails array{long:string, short:string, comment:string, isNobility:bool, source?:int, isOwn?:bool}
 */
final class FamilyTree
{
    /**
     * @param array<int, Row> $people
     * @param array<int, Row> $marriages
     * @param array<int, Row> $relations Further relations, for example foster parents
     * @param array<int, Row> $locations With the names of the country and the region as "country_name" and "region_name"
     * @param array<int, Row> $sources
     * @param array<string, array<int, string>> $names Names, titles and other short texts by table and uid
     * @param array<string, array<int, list<int>>> $links Uids of these records by field and person
     * @param int $hiddenPeople Number of people who are hidden and therefore missing
     * @param array<int, list<Photo>> $photos Photos and other files by person, also of hidden people
     * @param array<int, PhotoFile> $files
     * @param array<string, array<int, NameDetails>> $nameDetails Long and short form, comment and source of the names, by table and uid. "isOwn" tells that the record is visible and in a folder of the tree.
     * @param array<string, array<int, list<Row>>> $events Events in their order, by EventTypes::PERSON or COUPLE and the uid of the person or marriage
     * @param array<int, list<Row>> $furtherNames Further names in their order by person
     * @param array<string, array<int, list<Row>>> $sourceDetails Source details in their order, by table and uid of the record they belong to
     */
    public function __construct(
        public readonly array $people,
        public readonly array $marriages = [],
        public readonly array $relations = [],
        public readonly array $locations = [],
        public readonly array $sources = [],
        public readonly array $names = [],
        public readonly array $links = [],
        public readonly int $hiddenPeople = 0,
        public readonly array $photos = [],
        public readonly array $files = [],
        public readonly array $nameDetails = [],
        public readonly array $events = [],
        public readonly EventTypes $eventTypes = new EventTypes(),
        public readonly array $furtherNames = [],
        public readonly NameTypes $nameTypes = new NameTypes(),
        public readonly array $sourceDetails = []
    ) {
    }

    /**
     * Returns the family tree without these people, their marriages, relations and photos.
     *
     * @param list<int> $uids
     */
    public function withoutPeople(array $uids): self
    {
        $isMissing = array_fill_keys($uids, true);
        $keep = static fn (string $one, string $two): \Closure
            => static fn (array $row): bool => !isset($isMissing[self::getUid($row[$one])]) && !isset($isMissing[self::getUid($row[$two])]);
        $values = get_object_vars($this);
        $values['people'] = array_diff_key($this->people, $isMissing);
        $values['marriages'] = array_filter($this->marriages, $keep('self', 'spouse'));
        $values['relations'] = array_filter($this->relations, $keep('rself', 'relation'));
        $values['photos'] = array_diff_key($this->photos, $isMissing);

        return new self(...$values);
    }

    /**
     * Reads the uids of a field with references. Older records contain the table name before the uid.
     *
     * @return list<int>
     */
    public static function getUids(mixed $value): array
    {
        preg_match_all('/(\d+)(?=,|$)/', str_replace(' ', '', (string)$value), $matches);

        return array_values(array_filter(array_map(intval(...), $matches[1])));
    }

    public static function getUid(mixed $value): int
    {
        return self::getUids($value)[0] ?? 0;
    }

    /**
     * Returns the source details of a record.
     *
     * @param string $table "person", "marriage", "event" or "furthername"
     * @param string $fact For example "birth", empty for events and further names
     * @return list<Row>
     */
    public function getSourceDetails(string $table, int $uid, string $fact): array
    {
        return array_values(array_filter($this->sourceDetails[$table][$uid] ?? [], static fn (array $row): bool => (string)$row['fact'] === $fact));
    }

    /**
     * Returns the person or marriage a record belongs to.
     *
     * @param string $table "person", "marriage", "event" or "furthername"
     * @return array{string, int} Table and uid
     */
    public function findOwner(string $table, int $uid): array
    {
        $candidates = match ($table) {
            'event' => $this->events,
            'furthername' => ['person' => $this->furtherNames],
            default => [],
        };
        foreach ($candidates as $owner => $recordsByOwner) {
            foreach ($recordsByOwner as $ownerUid => $records) {
                if (in_array($uid, array_map(intval(...), array_column($records, 'uid')), true)) {
                    return [$owner === EventTypes::COUPLE ? 'marriage' : 'person', $ownerUid];
                }
            }
        }

        return [$table, $uid];
    }

    public function getName(string $table, mixed $value): string
    {
        return trim($this->names[$table][self::getUid($value)] ?? '');
    }

    /**
     * Returns the uids of the names of a person that are stored in a separate table and have a text, in their order.
     *
     * @return list<int>
     */
    public function getLinkedUids(string $field, string $table, int $personUid): array
    {
        return array_values(array_filter($this->links[$field][$personUid] ?? [], fn (int $uid): bool => trim($this->names[$table][$uid] ?? '') !== ''));
    }

    /**
     * Returns the texts of a field that is stored in a separate table, for example the given names.
     */
    public function getLinkedNames(string $field, string $table, int $personUid, string $separator = ' '): string
    {
        return trim(implode($separator, array_map(
            fn (int $uid): string => $this->names[$table][$uid] ?? '',
            $this->links[$field][$personUid] ?? []
        )));
    }
}
