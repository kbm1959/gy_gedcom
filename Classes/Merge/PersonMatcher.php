<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Recognizes the people of a file in a family tree
 *
 * Two people get points for everything that fits and lose points for everything that does not. As soon as somebody is
 * recognized, the relatives get points for that, too. So people without dates are found by their family. If there is a
 * second person who fits almost as well, or if anything contradicts, the user has to decide.
 */
final class PersonMatcher
{
    /** Points that are needed without a decision of the user: more than the same name and year of birth */
    private const CERTAIN = 10.0;
    /** Points that are needed to be shown to the user: a little less than the same name */
    private const POSSIBLE = 5.5;
    /** Points the best candidate must be ahead of the next one */
    private const LEAD = 3.0;
    private const MAX_CANDIDATES = 3;
    private const MAX_RELATIVE_POINTS = 10.0;
    private const PARENT_POINTS = 3.0;
    /** Points for an identifier from an earlier import: together with the same name, this is enough */
    private const HINT_POINTS = 8.0;
    /** Years from which on a different date is a contradiction, and from which on it is somebody else */
    private const CONFLICT_GAP = 5;
    private const IMPOSSIBLE_GAP = 15;

    /** @var array<int|string, PersonProfile> */
    private array $people = [];
    /** @var array<int, PersonProfile> */
    private array $tree = [];
    /** @var array<int|string, array<int, PersonMatch|null>> Null if two people can not be the same */
    private array $pairs = [];
    /** @var array<int, array<int|string, true>> People of the file who may be a person of the family tree */
    private array $pairsByUid = [];
    /** @var array<int|string, int> */
    private array $matched = [];
    /** @var array<int, int|string> */
    private array $matchedByUid = [];
    /** @var array<int|string, int|null> Decisions of the user: uid of the same person, or null if it is nobody */
    private array $decisions = [];
    /** @var array<string, int> How often a name exists, the higher number of both sides */
    private array $nameCounts = [];

    public function __construct(private readonly NameComparer $nameComparer)
    {
    }

    /**
     * @param array<int|string, PersonProfile> $people People of the file
     * @param array<int, PersonProfile> $tree
     * @param array<int|string, int|null> $decisions Uid of the same person, or null if it is nobody in the family tree. If
     *     the uid does not exist or two people have the same, the decision is ignored.
     */
    public function match(array $people, array $tree, array $decisions = []): MatchResult
    {
        $this->people = $people;
        $this->tree = $tree;
        $this->pairs = $this->pairsByUid = $this->matched = $this->matchedByUid = [];
        $this->decisions = array_intersect_key($decisions, $people);
        $this->countNames();
        $this->acceptDecisions();
        $this->findCandidates();

        // Relatives get points for the decisions, too.
        $changed = array_unique([...array_keys($this->pairs), ...$this->updateRelatives($this->matched)]);
        while ($changed !== []) {
            $new = $this->acceptCertain($changed);
            $changed = $this->updateRelatives($new);
        }
        $this->removeContradictions();

        return $this->buildResult();
    }

    private function acceptDecisions(): void
    {
        foreach ($this->decisions as $id => $uid) {
            if ($uid !== null && isset($this->tree[$uid]) && !isset($this->matchedByUid[$uid])) {
                $this->matched[$id] = $uid;
                $this->matchedByUid[$uid] = $id;
            } elseif ($uid !== null) {
                unset($this->decisions[$id]);
            }
        }
    }

    private function countNames(): void
    {
        $this->nameCounts = [];
        foreach ([$this->people, $this->tree] as $profiles) {
            $counts = array_count_values(array_map($this->getFullName(...), $profiles));
            foreach ($counts as $name => $count) {
                $this->nameCounts[$name] = max($count, $this->nameCounts[$name] ?? 0);
            }
        }
    }

    private function getFullName(PersonProfile $profile): string
    {
        // Only the first name, because "Johann" and "Johann Peter" may be the same person.
        return ($profile->givenNames[0] ?? '') . '|' . $profile->surname;
    }

    /**
     * Comparing everybody with everybody takes too long. Only people with a similar name or the same date of birth are
     * compared.
     */
    private function findCandidates(): void
    {
        $index = [];
        foreach ($this->tree as $uid => $profile) {
            foreach ($this->getSearchKeys($profile) as $key) {
                $index[$key][] = $uid;
            }
        }
        foreach ($this->people as $id => $person) {
            foreach ([$person->link, $person->hint] as $uid) {
                if (isset($this->tree[$uid])) {
                    $this->addPair($id, $uid);
                }
            }
            foreach ($this->getSearchKeys($person) as $key) {
                foreach ($index[$key] ?? [] as $uid) {
                    $this->addPair($id, $uid);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getSearchKeys(PersonProfile $profile): array
    {
        $keys = [];
        $surnames = array_unique(array_merge(...array_map(
            // The parts of a double name are often used alone.
            fn (string $name): array => array_map($this->nameComparer->getSoundKey(...), [str_replace(' ', '', $name), ...explode(' ', $name)]),
            $profile->getSurnames()
        )));
        foreach ($profile->givenNames as $givenName) {
            foreach ($this->nameComparer->getGivenNameKeys($givenName) as $key) {
                foreach ($surnames as $surname) {
                    $keys[] = 'n' . $key . '|' . $surname;
                }
                if ($profile->birth !== null && $profile->birth->from === $profile->birth->to) {
                    $keys[] = 'y' . $key . '|' . $profile->birth->from;
                }
            }
        }
        foreach (['b' => $profile->birth, 'c' => $profile->baptism] as $prefix => $date) {
            if ($date?->isDay()) {
                $keys[] = $prefix . $date->from . '-' . $date->month . '-' . $date->day;
            }
        }

        return array_values(array_unique($keys));
    }

    private function addPair(int|string $id, int $uid): void
    {
        if (!array_key_exists($id, $this->decisions) && !array_key_exists($uid, $this->pairs[$id] ?? [])) {
            $pair = $this->compare($this->people[$id], $this->tree[$uid]);
            $this->pairs[$id][$uid] = $pair;
            if ($pair !== null) {
                $this->pairsByUid[$uid][$id] = true;
            }
        }
    }

    /**
     * Accepts everybody who fits clearly better than all others.
     *
     * @param list<int|string> $ids
     * @return array<int|string, int>
     */
    private function acceptCertain(array $ids): array
    {
        $candidates = [];
        foreach ($ids as $id) {
            if (isset($this->matched[$id])) {
                continue;
            }
            $best = $this->getOpenPairs($id)[0] ?? null;
            if ($best !== null && $this->isCertain($best)) {
                $candidates[] = $best;
            }
        }
        usort($candidates, static fn (PersonMatch $a, PersonMatch $b): int => $b->score <=> $a->score);
        $new = [];
        foreach ($candidates as $match) {
            if (!isset($this->matchedByUid[$match->uid])) {
                $new[$match->person] = $this->matched[$match->person] = $match->uid;
                $this->matchedByUid[$match->uid] = $match->person;
            }
        }

        return $new;
    }

    private function isCertain(PersonMatch $match): bool
    {
        if ($match->conflicts !== [] || $match->score < self::CERTAIN) {
            return false;
        }
        if (in_array('link', $match->reasons, true)) {
            return true;
        }
        foreach ($this->getOpenPairs($match->person) as $other) {
            if ($other->uid !== $match->uid && $other->score > $match->score - self::LEAD) {
                return false;
            }
        }
        foreach (array_keys($this->pairsByUid[$match->uid] ?? []) as $id) {
            if ($id !== $match->person && !isset($this->matched[$id]) && $this->pairs[$id][$match->uid]?->score > $match->score - self::LEAD) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<PersonMatch> Candidates who are not recognized as somebody else, the best one first
     */
    private function getOpenPairs(int|string $id): array
    {
        $pairs = array_filter(
            $this->pairs[$id] ?? [],
            fn (?PersonMatch $pair): bool => $pair !== null && ($this->matchedByUid[$pair->uid] ?? $id) === $id
        );
        usort($pairs, static fn (PersonMatch $a, PersonMatch $b): int => $b->score <=> $a->score ?: $a->uid <=> $b->uid);

        return $pairs;
    }

    /**
     * Compares the relatives of people who were just recognized again.
     *
     * @param array<int|string, int> $new
     * @return list<int|string> People of the file whose points may have changed
     */
    private function updateRelatives(array $new): array
    {
        $changed = [];
        foreach ($new as $id => $uid) {
            $person = $this->people[$id];
            $other = $this->tree[$uid];
            foreach ([[[$person->father], [$other->father]], [[$person->mother], [$other->mother]], [$person->partners, $other->partners], [$person->children, $other->children]] as [$ids, $uids]) {
                foreach (array_filter($ids, static fn (int|string|null $key): bool => $key !== null) as $relative) {
                    $changed[$relative] = true;
                    foreach (array_filter($uids) as $otherRelative) {
                        $this->addPair($relative, (int)$otherRelative);
                    }
                }
            }
            // Others may have lost their best candidate.
            foreach (array_keys($this->pairsByUid[$uid] ?? []) as $rival) {
                $changed[$rival] = true;
            }
            foreach ($other->getRelatives() as $relative) {
                foreach (array_keys($this->pairsByUid[$relative] ?? []) as $rival) {
                    $changed[$rival] = true;
                }
            }
        }
        $changed = array_filter(array_keys($changed), fn (int|string $id): bool => !isset($this->matched[$id]));
        foreach ($changed as $id) {
            $this->comparePairsAgain($id);
        }

        return array_values($changed);
    }

    private function comparePairsAgain(int|string $id): void
    {
        foreach ($this->pairs[$id] ?? [] as $uid => $pair) {
            if ($pair !== null) {
                $this->pairs[$id][$uid] = $this->compare($this->people[$id], $this->tree[$uid]);
            }
        }
    }

    /**
     * People recognized later may contradict earlier ones. Then the user has to decide.
     */
    private function removeContradictions(): void
    {
        $matched = array_diff_key($this->matched, $this->decisions);
        foreach ($matched as $id => $uid) {
            $this->pairs[$id][$uid] = $this->compare($this->people[$id], $this->tree[$uid]);
        }
        foreach ($matched as $id => $uid) {
            if ($this->pairs[$id][$uid] === null || $this->pairs[$id][$uid]->conflicts !== []) {
                unset($this->matched[$id], $this->matchedByUid[$uid]);
            }
        }
    }

    private function buildResult(): MatchResult
    {
        $certain = $uncertain = $new = [];
        foreach (array_keys($this->people) as $id) {
            if (isset($this->matched[$id])) {
                $uid = $this->matched[$id];
                $certain[$id] = array_key_exists($id, $this->decisions) ? $this->describeDecision($id, $uid) : $this->pairs[$id][$uid];
                continue;
            }
            $this->comparePairsAgain($id);
            $candidates = array_values(array_filter($this->getOpenPairs($id), static fn (PersonMatch $pair): bool => $pair->score >= self::POSSIBLE || array_intersect(['link', 'hint'], $pair->reasons) !== []));
            if ($candidates === []) {
                $new[] = $id;
            } else {
                $uncertain[$id] = array_slice($candidates, 0, self::MAX_CANDIDATES);
            }
        }

        $isEmpty = fn (int|string $id): bool => $this->people[$id]->isEmpty();

        return new MatchResult(
            $certain,
            $uncertain,
            array_values(array_filter($new, static fn (int|string $id): bool => !$isEmpty($id))),
            array_values(array_filter($new, $isEmpty))
        );
    }

    private function describeDecision(int|string $id, int $uid): PersonMatch
    {
        $pair = $this->compare($this->people[$id], $this->tree[$uid]);

        return new PersonMatch($id, $uid, $pair->score ?? 0.0, ['decision', ...($pair->reasons ?? [])], $pair->conflicts ?? []);
    }

    /**
     * Returns null if two people can not be the same.
     */
    private function compare(PersonProfile $person, PersonProfile $other): ?PersonMatch
    {
        $isLinked = $person->link === $other->key;
        $reasons = $isLinked ? ['link'] : [];
        $conflicts = [];
        $score = $isLinked ? 12.0 : 0.0;

        if ($person->sex !== '' && $other->sex !== '' && $person->sex !== $other->sex) {
            if (!$isLinked) {
                return null;
            }
            $conflicts[] = 'sex';
        }

        $givenName = $this->nameComparer->compareGivenNames($person->givenNames, $other->givenNames);
        $isSameGivenName = $givenName !== null && $givenName >= NameComparer::SAME;
        $score += match (true) {
            $givenName === null => 0.0,
            $isSameGivenName => 3 * $givenName,
            $givenName >= 0.5 => 1.0,
            default => -4.0,
        };
        [$points, $isSameSurname] = $this->compareSurnames($person, $other);
        $score += $points;
        if ($isSameGivenName && $isSameSurname) {
            $reasons[] = 'name';
            if ($person->surname !== '') {
                $isUnique = ($this->nameCounts[$this->getFullName($person)] ?? 1) === 1 && ($this->nameCounts[$this->getFullName($other)] ?? 1) === 1;
                $score += $isUnique ? 1.0 : -1.0;
            }
        } elseif ($isSameGivenName) {
            $reasons[] = 'givenName';
        }
        $isNamelessOnBothSides = $person->givenNames === [] && $other->givenNames === [];
        $isHinted = $person->hint === $other->key
            // Brothers and sisters often share the other names.
            && ($isNamelessOnBothSides || $this->nameComparer->compareGivenNames(array_slice($person->givenNames, 0, 1), array_slice($other->givenNames, 0, 1)) >= NameComparer::SAME)
            // A married name is not enough: two women of the same family may have it.
            && ($person->surname === $other->surname || ($this->nameComparer->compareSurnames([$person->surname], [$other->surname]) ?? 0.0) >= NameComparer::SAME);
        if ($isHinted) {
            $reasons[] = 'hint';
            $score += self::HINT_POINTS;
        }

        // Somebody whose own dates are wrong can still be recognized.
        $isImpossible = !$this->isDeadBeforeBirth($person, $person) && !$this->isDeadBeforeBirth($other, $other)
            && ($this->isDeadBeforeBirth($person, $other) || $this->isDeadBeforeBirth($other, $person));
        $birth = $this->compareBirth($person, $other);
        $death = $this->compareDeath($person, $other);
        foreach (['birth' => $birth, 'death' => $death] as $event => [$points, $gap]) {
            $score += $points;
            if ($points >= 1) {
                $reasons[] = $event;
            }
            if ($gap > self::CONFLICT_GAP) {
                $conflicts[] = $event;
            }
            $isImpossible = $isImpossible || $gap > self::IMPOSSIBLE_GAP;
        }
        if ($isImpossible) {
            if (!$isLinked) {
                return null;
            }
            $conflicts[] = 'birth';
        }

        $places = ($this->isSamePlace($person->birthPlace, $other->birthPlace) ? 1.0 : 0.0) + ($this->isSamePlace($person->deathPlace, $other->deathPlace) ? 0.5 : 0.0);
        if ($places > 0) {
            $reasons[] = 'place';
            $score += $places;
        }

        [$points, $hasOtherParents] = $this->compareRelatives($person, $other);
        $score += min(self::MAX_RELATIVE_POINTS, $points);
        if ($points >= 1) {
            $reasons[] = 'relatives';
        }
        if ($hasOtherParents) {
            $conflicts[] = 'parents';
        }

        // "Kathleen Agnes" and "Kathleen Angus" are the same person if the days of birth and death are the same.
        if ($givenName !== null && !$isSameGivenName && !($givenName >= 0.5 && $birth[2] && $death[2])) {
            $conflicts[] = 'givenName';
        }
        // Without a name, somebody is only recognized by the day of birth and the parents, or by an earlier import and a relative.
        $isKnownNameless = $isNamelessOnBothSides && (($birth[2] && $points >= 2 * self::PARENT_POINTS) || ($isHinted && $points >= self::PARENT_POINTS));
        if ($givenName === null && !$isLinked && !$isKnownNameless) {
            $conflicts[] = 'unknownName';
        }

        return new PersonMatch($person->key, (int)$other->key, $score, $reasons, array_values(array_unique($conflicts)));
    }

    /**
     * @return array{float, bool} Points and whether the surnames are the same
     */
    private function compareSurnames(PersonProfile $person, PersonProfile $other): array
    {
        if ($person->surname !== '' && $other->surname !== '') {
            $similarity = $this->nameComparer->compareSurnames([$person->surname], [$other->surname]);
            if ($similarity >= NameComparer::SAME) {
                return [3 * $similarity, true];
            }
        }
        // Many files contain women only with the name of their husband.
        $similarity = $this->nameComparer->compareSurnames($person->getSurnames(), $other->getSurnames());

        return match (true) {
            $similarity === null => [0.0, false],
            $similarity >= NameComparer::SAME => [1.5, true],
            default => [-3.0, false],
        };
    }

    private function isDeadBeforeBirth(PersonProfile $dead, PersonProfile $born): bool
    {
        $death = $dead->death ?? $dead->burial;
        $birth = $born->birth ?? $born->baptism?->toBirth();

        return $death !== null && $birth !== null && $death->to < $birth->from;
    }

    /**
     * @return array{float, int, bool} Points, years between the dates and whether it is the same day
     */
    private function compareBirth(PersonProfile $person, PersonProfile $other): array
    {
        $baptism = 0.0;
        if ($person->baptism !== null && $other->baptism !== null && $person->baptism->isDay() && $person->baptism->compare($other->baptism) === DateAgreement::Day) {
            $baptism = 3.0;
        }
        [$points, $gap, $isSameDay] = $this->compareDates(
            $person->birth ?? $person->baptism?->toBirth(),
            $other->birth ?? $other->baptism?->toBirth(),
            ['day' => 6.0, 'almost' => 2.5, 'year' => 3.0]
        );

        return [$points + $baptism, $gap, $isSameDay || $baptism > 0];
    }

    /**
     * @return array{float, int, bool}
     */
    private function compareDeath(PersonProfile $person, PersonProfile $other): array
    {
        return $this->compareDates($person->death ?? $person->burial, $other->death ?? $other->burial, ['day' => 5.0, 'almost' => 2.0, 'year' => 2.5]);
    }

    /**
     * @param array{day:float, almost:float, year:float} $points
     * @return array{float, int, bool}
     */
    private function compareDates(?EventDate $date, ?EventDate $other, array $points): array
    {
        if ($date === null || $other === null) {
            return [0.0, 0, false];
        }
        $gap = $date->getGap($other);

        $agreement = $date->compare($other);

        return [match ($agreement) {
            DateAgreement::Day => $points['day'],
            DateAgreement::AlmostDay => $points['almost'],
            DateAgreement::Year => $points['year'],
            DateAgreement::OtherDay => 0.0,
            DateAgreement::Possible => $date->isUseful() && $other->isUseful() ? 1.5 : 0.0,
            DateAgreement::Different => match (true) {
                $gap <= 2 => -1.0,
                $gap <= self::CONFLICT_GAP => -3.0,
                default => -6.0,
            },
        }, $gap, $agreement === DateAgreement::Day];
    }

    private function isSamePlace(string $one, string $two): bool
    {
        return $one !== '' && $two !== '' && $this->nameComparer->compare($one, $two) >= NameComparer::SAME;
    }

    /**
     * @return array{float, bool} Points and whether one of the parents is somebody else
     */
    private function compareRelatives(PersonProfile $person, PersonProfile $other): array
    {
        $points = 0.0;
        $hasOtherParents = false;
        foreach (['father', 'mother'] as $role) {
            $parent = $person->$role;
            $otherParent = $other->$role;
            if ($parent === null || $otherParent === null) {
                continue;
            }
            $isMatched = $this->isMatched($parent, $otherParent);
            if ($isMatched === false) {
                $hasOtherParents = true;
            }
            $points += match ($isMatched) {
                true => self::PARENT_POINTS,
                false => -4.0,
                null => 1.5 * $this->compareNames($parent, $otherParent),
            };
        }
        $points += $this->compareGroups($person->partners, $other->partners, 4.0, 2.0, 1);
        $points += $this->compareGroups($person->children, $other->children, 3.0, 1.0, 2);

        return [$points, $hasOtherParents];
    }

    /**
     * @param array<int|string> $ids
     * @param array<int|string> $uids
     */
    private function compareGroups(array $ids, array $uids, float $pointsForMatch, float $pointsForName, int $max): float
    {
        $points = [];
        foreach ($uids === [] ? [] : $ids as $id) {
            $best = 0.0;
            foreach ($uids as $uid) {
                $isMatched = $this->isMatched($id, $uid);
                if ($isMatched === true) {
                    $best = $pointsForMatch;
                    break;
                }
                if ($isMatched === null) {
                    $best = max($best, $pointsForName * $this->compareNames($id, $uid));
                }
            }
            $points[] = $best;
        }
        rsort($points);

        return array_sum(array_slice($points, 0, $max));
    }

    /**
     * @return bool|null Null if none of them is recognized yet
     */
    private function isMatched(int|string $id, int|string $uid): ?bool
    {
        if (!isset($this->matched[$id]) && !isset($this->matchedByUid[$uid])) {
            return null;
        }

        return ($this->matched[$id] ?? null) === $uid;
    }

    /**
     * Returns 1 for the same name, -1 for a different one and 0 if this is not known.
     */
    private function compareNames(int|string $id, int|string $uid): int
    {
        $person = $this->people[$id];
        $other = $this->tree[$uid];
        $givenName = $this->nameComparer->compareGivenNames($person->givenNames, $other->givenNames);
        $surname = $this->nameComparer->compareSurnames($person->getSurnames(), $other->getSurnames());

        return match (true) {
            $givenName === null => 0,
            $givenName < 0.5 => -1,
            $givenName >= NameComparer::SAME && ($surname === null || $surname >= NameComparer::SAME) => 1,
            default => 0,
        };
    }
}
