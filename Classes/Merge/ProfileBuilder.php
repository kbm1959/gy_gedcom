<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\RecordDraft;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Prepares the people of a family tree and of a file for the comparison
 */
final class ProfileBuilder
{
    public function __construct(private readonly NameComparer $nameComparer)
    {
    }

    /**
     * @return array<int, PersonProfile>
     */
    public function buildFromTree(FamilyTree $tree): array
    {
        $profiles = $parents = $couples = $marriedNames = [];
        foreach ($tree->marriages as $marriage) {
            $couple = [FamilyTree::getUid($marriage['self']), FamilyTree::getUid($marriage['spouse'])];
            $couples[] = $couple;
            foreach ($couple as $uid) {
                $field = $tree->people[$uid]['gender'] === 'f' ? 'f_marriage_name' : 'm_marriage_name';
                $marriedNames[$uid][] = $tree->getName('surnames', $marriage[$field]);
            }
        }
        $getPlace = static fn (mixed $value): string => (string)($tree->locations[FamilyTree::getUid($value)]['city'] ?? '');
        foreach ($tree->people as $uid => $person) {
            $profiles[$uid] = $this->build(
                $uid,
                $person,
                $tree->getLinkedNames('first_name', 'givennames', $uid),
                $tree->getName('surnames', $person['birth_name']),
                [...$marriedNames[$uid] ?? [], ...array_map(strval(...), array_column($tree->furtherNames[$uid] ?? [], 'surname'))],
                $getPlace($person['birth_location']),
                $getPlace($person['death_location'])
            );
            $parents[$uid] = [FamilyTree::getUid($person['father']), FamilyTree::getUid($person['mother'])];
        }

        return $this->connect($profiles, $parents, $couples);
    }

    /**
     * @param array<int|string, int> $links Uids in the family tree that are proven, by identifier in the file
     * @return array<int|string, PersonProfile>
     */
    public function buildFromPlan(ImportPlan $plan, array $links = []): array
    {
        $profiles = $parents = $couples = $marriedNames = [];
        foreach ($plan->marriages as $marriage) {
            $couples[] = [$marriage->getKey('self'), $marriage->getKey('spouse')];
            $marriedNames[$marriage->getKey('self')][] = $marriage->getKey('m_marriage_name');
            $marriedNames[$marriage->getKey('spouse')][] = $marriage->getKey('f_marriage_name');
        }
        $getPlace = static fn (RecordDraft $person, string $field): string => (string)($plan->places[$person->getKey($field)]->fields['city'] ?? '');
        foreach ($plan->people as $id => $person) {
            $profiles[$id] = $this->build(
                $id,
                $person->fields,
                implode(' ', $person->references['first_name']['keys'] ?? []),
                $person->getKey('birth_name'),
                [...$marriedNames[$id] ?? [], ...array_map(static fn (RecordDraft $name): string => (string)$name->fields['surname'], $person->furtherNames)],
                $getPlace($person, 'birth_location'),
                $getPlace($person, 'death_location'),
                $links[$id] ?? 0
            );
            $parents[$id] = [$person->getKey('father'), $person->getKey('mother')];
        }

        return $this->connect($profiles, $parents, $couples);
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $otherSurnames Married names and further names
     */
    private function build(
        int|string $key,
        array $fields,
        string $givenNames,
        string $surname,
        array $otherSurnames,
        string $birthPlace,
        string $deathPlace,
        int $link = 0
    ): PersonProfile {
        return new PersonProfile(
            $key,
            in_array($fields['gender'], ['m', 'f'], true) ? $fields['gender'] : '',
            $this->nameComparer->splitGivenName($givenNames),
            $this->nameComparer->normalizeSurname($surname),
            array_values(array_filter(array_map($this->nameComparer->normalizeSurname(...), $otherSurnames), static fn (string $name): bool => $name !== '')),
            EventDate::create($fields, 'birth'),
            EventDate::create($fields, 'baptism'),
            EventDate::create($fields, 'death'),
            EventDate::create($fields, 'burial'),
            $this->getCity($birthPlace),
            $this->getCity($deathPlace),
            $link
        );
    }

    /**
     * Returns only the first part, because the parts behind it differ in most files.
     */
    private function getCity(string $place): string
    {
        return trim($this->nameComparer->fold(explode(',', $place)[0]));
    }

    /**
     * @template TKey of int|string
     * @param array<TKey, PersonProfile> $profiles
     * @param array<int|string, array{int|string, int|string}> $parents Father and mother
     * @param list<array{int|string, int|string}> $couples
     * @return array<TKey, PersonProfile>
     */
    private function connect(array $profiles, array $parents, array $couples): array
    {
        foreach ($parents as $key => [$father, $mother]) {
            if (isset($profiles[$father])) {
                // The key of the array, because PHP converts identifiers that are numbers.
                $profiles[$key]->father = $profiles[$father]->key;
                $profiles[$father]->children[$key] = $key;
            }
            if (isset($profiles[$mother])) {
                $profiles[$key]->mother = $profiles[$mother]->key;
                $profiles[$mother]->children[$key] = $key;
            }
            $couples[] = [$father, $mother];
        }
        foreach ($couples as [$one, $two]) {
            if (isset($profiles[$one], $profiles[$two])) {
                $profiles[$one]->partners[$two] = $profiles[$two]->key;
                $profiles[$two]->partners[$one] = $profiles[$one]->key;
            }
        }

        return $profiles;
    }
}
