<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Tree\EventTypes;

/**
 * Finds the events of a file among the events of the same person or couple in the family tree
 *
 * An event may happen several times, for example a census. Therefore, two events of the same type are only the same if
 * their date, place or text agrees and nothing contradicts.
 *
 * @phpstan-type Event array{fields:array<string, mixed>, place:string}
 */
final class EventMatcher
{
    private const CONTRADICTION = -1;

    public function __construct(
        private readonly NameComparer $nameComparer,
        private readonly PersonDescriber $personDescriber
    ) {
    }

    /**
     * @param array<int, Event> $fileEvents
     * @param array<int, Event> $treeEvents
     * @return array{same:array<int, int>, similar:array<int, int>} Keys of the events in the family tree by key of the event
     *     in the file. "Similar" are events that may be the same, but the user has to decide.
     */
    public function match(array $fileEvents, array $treeEvents, EventTypes $eventTypes = new EventTypes()): array
    {
        $scores = $similar = [];
        foreach ($fileEvents as $fileKey => $fileEvent) {
            foreach ($treeEvents as $treeKey => $treeEvent) {
                if ($this->getType($fileEvent['fields'], $eventTypes) !== $this->getType($treeEvent['fields'], $eventTypes)) {
                    continue;
                }
                $parts = [
                    $this->compareDates($fileEvent['fields'], $treeEvent['fields']),
                    $this->compareTexts((string)($fileEvent['fields']['event_text'] ?? ''), (string)($treeEvent['fields']['event_text'] ?? '')),
                    $this->comparePlaces($fileEvent['place'], $treeEvent['place']),
                ];
                $isContradiction = in_array(self::CONTRADICTION, $parts, true);
                if (!$isContradiction && array_sum($parts) > 0) {
                    $scores[$fileKey . '-' . $treeKey] = array_sum($parts);
                }
                if (!$isContradiction || $this->isSameTime($fileEvent['fields'], $treeEvent['fields'])) {
                    $similar[$fileKey] ??= $treeKey;
                }
            }
        }

        // The best pairs come first, and every event is used only once.
        arsort($scores);
        $same = [];
        foreach (array_keys($scores) as $pair) {
            [$fileKey, $treeKey] = array_map(intval(...), explode('-', $pair));
            if (!isset($same[$fileKey]) && !in_array($treeKey, $same, true)) {
                $same[$fileKey] = $treeKey;
            }
        }

        return ['same' => $same, 'similar' => array_diff_key($similar, $same)];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function getType(array $fields, EventTypes $eventTypes): string
    {
        $type = (string)$fields['event_type'] ?: EventTypes::OTHER;

        return $type === EventTypes::OTHER ? $type . '|' . $this->nameComparer->normalize($eventTypes->getNameKey((string)($fields['event_name'] ?? ''))) : $type;
    }

    /**
     * @param array<string, mixed> $file
     * @param array<string, mixed> $tree
     */
    private function compareDates(array $file, array $tree): int
    {
        $fileText = $this->personDescriber->formatDate($file, 'event');
        $treeText = $this->personDescriber->formatDate($tree, 'event');
        if ($fileText === '' || $treeText === '') {
            return 0;
        }
        if ($fileText === $treeText) {
            return 4;
        }
        $fileDate = EventDate::create($file, 'event');
        $treeDate = EventDate::create($tree, 'event');
        // Ten years in a place are something else than one day there.
        $isTimespan = in_array(DatePrecision::Timespan->value, [(int)($file['event_precision'] ?? 0), (int)($tree['event_precision'] ?? 0)], true);
        if ($fileDate === null || $treeDate === null || $isTimespan) {
            return self::CONTRADICTION;
        }

        return $fileDate->isSameAs($treeDate) || $fileDate->isMoreExactThan($treeDate) || $treeDate->isMoreExactThan($fileDate) ? 2 : self::CONTRADICTION;
    }

    /**
     * @param array<string, mixed> $file
     * @param array<string, mixed> $tree
     */
    private function isSameTime(array $file, array $tree): bool
    {
        $fileDate = EventDate::create($file, 'event');
        $treeDate = EventDate::create($tree, 'event');

        // The year is often wrong by one, for example if somebody emigrated in winter.
        return $fileDate !== null && $treeDate !== null && $fileDate->getGap($treeDate) <= 1;
    }

    private function compareTexts(string $file, string $tree): int
    {
        [$file, $tree] = [$this->nameComparer->normalize($file), $this->nameComparer->normalize($tree)];

        return match (true) {
            $file === '' || $tree === '' => 0,
            $file === $tree => 2,
            str_contains($file, $tree), str_contains($tree, $file) => 1,
            default => self::CONTRADICTION,
        };
    }

    private function comparePlaces(string $file, string $tree): int
    {
        return match (true) {
            $file === '' || $tree === '' => 0,
            $this->nameComparer->isSamePlace($file, $tree) => 2,
            default => self::CONTRADICTION,
        };
    }
}
