<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Export;

use KBM\GyGedcom\Tree\FamilyTree;

/**
 * Builds the families of a family tree from marriages, parents, foster parents and adoptive parents
 */
final class FamilyBuilder
{
    /** Comments of further relations that describe a parent */
    private const PARENT_COMMENT = '/^\s*(?:(pflege|foster)|(?:adoptiv|adoptive))[\s-]*(?:(vater|father)|mutter|mother)\b[\s:,.;-]*(.*)$/isu';

    /** Comments of further relations the import writes for foster and adoptive parents */
    public const PARENTS = [
        'foster' => ['father' => 'Pflegevater', 'mother' => 'Pflegemutter'],
        'adopted' => ['father' => 'Adoptivvater', 'mother' => 'Adoptivmutter'],
    ];

    /** @var array<string, Family> */
    private array $families = [];
    /** @var array<string, list<string>> Identifiers of the families by parents */
    private array $idsByParents = [];

    /**
     * @return array{families:array<string, Family>, otherRelations:array<int, array<string, mixed>>}
     */
    public function build(FamilyTree $tree): array
    {
        $this->families = $this->idsByParents = [];

        $marriages = $tree->marriages;
        uasort($marriages, static fn (array $a, array $b): int => self::getDate($a, 'marriage') <=> self::getDate($b, 'marriage') ?: $a['uid'] <=> $b['uid']);
        foreach ($marriages as $marriage) {
            $this->addFamily(...$this->assignRoles($tree, $marriage), marriage: $marriage);
        }

        $people = $tree->people;
        uasort($people, static fn (array $a, array $b): int => self::getDate($a, 'birth') <=> self::getDate($b, 'birth') ?: $a['uid'] <=> $b['uid']);
        foreach ($people as $uid => $person) {
            $father = FamilyTree::getUid($person['father']);
            $mother = FamilyTree::getUid($person['mother']);
            $father = isset($people[$father]) ? $father : 0;
            $mother = isset($people[$mother]) ? $mother : 0;
            if ($father > 0 || $mother > 0) {
                $this->findFamily($father, $mother)->children[$uid] = ['kind' => 'birth', 'note' => ''];
            }
        }

        // This adds families, so it has to happen first.
        $otherRelations = $this->addFosterParents($tree);

        return ['families' => $this->families, 'otherRelations' => $otherRelations];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function getDate(array $row, string $event): int
    {
        return ((int)$row[$event . '_year'] ?: 9999) * 10000 + (int)$row[$event . '_month'] * 100 + (int)$row[$event . '_day'];
    }

    /**
     * Returns husband and wife. A same-sex couple keeps the order of the marriage record.
     *
     * @param array<string, mixed> $marriage
     * @return array{int, int}
     */
    private function assignRoles(FamilyTree $tree, array $marriage): array
    {
        $self = FamilyTree::getUid($marriage['self']);
        $spouse = FamilyTree::getUid($marriage['spouse']);
        $genders = [$tree->people[$self]['gender'], $tree->people[$spouse]['gender']];
        $isSwapped = ($genders[0] === 'f' && $genders[1] !== 'f') || ($genders[1] === 'm' && $genders[0] !== 'm');

        return $isSwapped ? [$spouse, $self] : [$self, $spouse];
    }

    /**
     * Foster and adoptive parents are further relations of the child. Two of them form a family.
     *
     * @return array<int, array<string, mixed>> The relations that are something else
     */
    private function addFosterParents(FamilyTree $tree): array
    {
        $parents = $others = [];
        foreach ($tree->relations as $uid => $relation) {
            if (preg_match(self::PARENT_COMMENT, trim((string)$relation['r_comment']), $matches) !== 1) {
                $others[$uid] = $relation;
                continue;
            }
            $kind = $matches[1] !== '' ? 'foster' : 'adopted';
            $role = $matches[2] !== '' ? 'father' : 'mother';
            $parents[FamilyTree::getUid($relation['rself'])][$kind][$role][] = [FamilyTree::getUid($relation['relation']), trim($matches[3]), $uid];
        }
        foreach ($parents as $child => $kinds) {
            foreach ($kinds as $kind => $roles) {
                $fathers = $roles['father'] ?? [];
                $mothers = $roles['mother'] ?? [];
                for ($index = 0; $index < max(count($fathers), count($mothers)); $index++) {
                    [$father, $fatherNote, $fatherRelation] = $fathers[$index] ?? [0, '', 0];
                    [$mother, $motherNote, $motherRelation] = $mothers[$index] ?? [0, '', 0];
                    $family = $this->findFamily($father, $mother);
                    if (isset($family->children[$child])) {
                        // A child can be connected with a family only once.
                        $others += array_intersect_key($tree->relations, [$fatherRelation => true, $motherRelation => true]);
                    } else {
                        $note = trim($fatherNote . "\n" . $motherNote);
                        $family->children[$child] = ['kind' => $kind, 'note' => $note, 'comments' => $this->findComments($tree, $kind, $note, [$father => $fatherRelation, $mother => $motherRelation])];
                    }
                }
            }
        }

        return $others;
    }

    /**
     * Returns the comments the import would not restore from the kind of the family and the note.
     *
     * @param array<int, int> $relations Uids of the relations by uid of the parent
     * @return array<int, string> By uid of the parent
     */
    private function findComments(FamilyTree $tree, string $kind, string $note, array $relations): array
    {
        $comments = [];
        foreach (array_filter($relations) as $parent => $relation) {
            $role = ['m' => 'father', 'f' => 'mother'][$tree->people[$parent]['gender']] ?? '';
            $comment = trim((string)$tree->relations[$relation]['r_comment']);
            if ($role === '' || $comment !== trim(self::PARENTS[$kind][$role] . ' ' . $note)) {
                $comments[$parent] = $comment;
            }
        }

        return $comments;
    }

    private function findFamily(int $father, int $mother): Family
    {
        $id = $this->idsByParents[$this->getKey($father, $mother)][0] ?? null;

        return $id === null ? $this->addFamily($father, $mother) : $this->families[$id];
    }

    /**
     * @param array<string, mixed>|null $marriage
     */
    private function addFamily(int $husband, int $wife, ?array $marriage = null): Family
    {
        $family = new Family('F' . (count($this->families) + 1), $husband, $wife, $marriage);
        $this->families[$family->id] = $family;
        $this->idsByParents[$this->getKey($husband, $wife)][] = $family->id;

        return $family;
    }

    private function getKey(int $one, int $two): string
    {
        return min($one, $two) . '-' . max($one, $two);
    }
}
