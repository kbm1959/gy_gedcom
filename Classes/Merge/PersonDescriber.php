<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Gedcom\DateFormatter;
use KBM\GyGedcom\Gedcom\DatePrecision;
use KBM\GyGedcom\Gedcom\GedcomDate;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Describes people of the file and of the family tree in the same way, so they can be shown side by side
 *
 * @phpstan-type Description array{id:int|string, name:string, sex:string, birth:string, death:string, parents:string, partners:string, children:string, isHidden:bool}
 */
final class PersonDescriber
{
    public function __construct(private readonly DateFormatter $dateFormatter)
    {
    }

    /**
     * @param array<int, PersonProfile> $profiles
     * @return array<int, Description>
     */
    public function describeTree(FamilyTree $tree, array $profiles): array
    {
        $names = $people = [];
        foreach ($tree->people as $uid => $person) {
            $names[$uid] = $this->join(' ', $tree->getLinkedNames('title', 'titles', $uid), $tree->getLinkedNames('first_name', 'givennames', $uid), $tree->getName('surnames', $person['birth_name'])) ?: '#' . $uid;
        }
        $getPlace = static fn (mixed $value): string => (string)($tree->locations[FamilyTree::getUid($value)]['city'] ?? '');
        foreach ($tree->people as $uid => $person) {
            $people[$uid] = $this->describe($profiles[$uid], $names, $person, $getPlace($person['birth_location']), $getPlace($person['death_location']));
        }

        return $people;
    }

    /**
     * @param array<int|string, PersonProfile> $profiles
     * @return array<int|string, Description>
     */
    public function describePlan(ImportPlan $plan, array $profiles): array
    {
        $names = $people = [];
        foreach ($plan->people as $id => $person) {
            $names[$id] = $this->join(' ', ...($person->references['title']['keys'] ?? []), ...($person->references['first_name']['keys'] ?? []), ...[$person->getKey('birth_name')]) ?: '@' . $id . '@';
        }
        $getPlace = static fn (string $key): string => (string)($plan->places[$key]->fields['city'] ?? '');
        foreach ($plan->people as $id => $person) {
            $people[$id] = $this->describe($profiles[$id], $names, $person->fields, $getPlace($person->getKey('birth_location')), $getPlace($person->getKey('death_location')));
        }

        return $people;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function formatDate(array $fields, string $event): string
    {
        $get = static fn (string $field): int => (int)($fields[$event . '_' . $field] ?? 0);

        return $this->dateFormatter->format(new GedcomDate(
            DatePrecision::tryFrom($get('precision')) ?? DatePrecision::Exactly,
            $get('day'),
            $get('month'),
            $get('year'),
            $get('day_two'),
            $get('month_two'),
            $get('year_two')
        ));
    }

    /**
     * @param array<int|string, string> $names
     * @param array<string, mixed> $fields
     * @return Description
     */
    private function describe(PersonProfile $profile, array $names, array $fields, string $birthPlace, string $deathPlace): array
    {
        $getNames = static fn (array $keys): string => implode(', ', array_map(
            static fn (int|string $key): string => $names[$key],
            array_filter($keys, static fn (int|string|null $key): bool => $key !== null)
        ));

        return [
            'id' => $profile->key,
            'name' => $names[$profile->key],
            'sex' => (string)$fields['gender'],
            'birth' => $this->join(', ', $this->formatDate($fields, 'birth'), $birthPlace),
            'death' => $this->join(', ', $this->formatDate($fields, 'death'), $deathPlace),
            'parents' => $getNames([$profile->father, $profile->mother]),
            'partners' => $getNames($profile->partners),
            'children' => $getNames($profile->children),
            'isHidden' => (int)($fields['hidden'] ?? 0) === 1,
        ];
    }

    private function join(string $separator, string ...$parts): string
    {
        return implode($separator, array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
