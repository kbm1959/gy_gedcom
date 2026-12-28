<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

use KBM\GyGedcom\Check\CheckResult;
use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Tree\FamilyTree;

/**
 * State of a merge before it is saved, with the decisions made so far
 */
final class MergeDraft
{
    /**
     * @param array<int|string, PersonProfile> $filePeople
     * @param array<int, PersonProfile> $treePeople
     * @param bool $isBranchUnknown Whether the person whose branch should be merged does not exist
     */
    public function __construct(
        public readonly GedcomDocument $document,
        public readonly CheckResult $check,
        public readonly ImportPlan $file,
        public readonly FamilyTree $tree,
        public readonly array $filePeople,
        public readonly array $treePeople,
        public readonly MatchResult $matches,
        public readonly Comparison $comparison,
        public readonly MergePlan $plan,
        public readonly Decisions $decisions,
        public readonly bool $isBranchUnknown = false
    ) {
    }

    /**
     * Returns whether everything is decided and there is something to do.
     */
    public function isReady(): bool
    {
        return !$this->isBranchUnknown && $this->matches->uncertain === [] && $this->plan->loop === [] && !$this->plan->isEmpty();
    }

    /**
     * Returns a value for each person that changes if the merge would do something else with them, for example because
     * somebody edited the family tree.
     *
     * @return array<int|string, string>
     */
    public function getHashes(): array
    {
        $hashes = array_fill_keys($this->matches->new, 'new');
        foreach ($this->matches->certain as $id => $match) {
            $hashes[$id] = md5($match->uid . implode('', array_map(
                static fn (Change $change): string => $change->hash . (int)$change->isTaken,
                $this->comparison->changes[$id]
            )));
        }
        ksort($hashes);

        return $hashes;
    }
}
