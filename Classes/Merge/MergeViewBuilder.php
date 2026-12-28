<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Prepares the people of a merge for the backend module
 *
 * @phpstan-import-type Description from PersonDescriber
 */
final class MergeViewBuilder
{
    /** With more rows, a form can have more fields than PHP accepts */
    private const ROWS = [MergeView::UNCERTAIN => 25, MergeView::CERTAIN => 25, MergeView::NEW => 50, MergeView::SKIPPED => 50];

    public function __construct(private readonly PersonDescriber $personDescriber)
    {
    }

    /**
     * @param string $name Empty for the first one with something to do
     */
    public function build(MergeDraft $draft, string $name, int $page): MergeView
    {
        $matches = $draft->matches;
        $people = [
            MergeView::UNCERTAIN => array_keys($matches->uncertain),
            MergeView::CERTAIN => $this->sortByImportance($draft),
            MergeView::NEW => $matches->new,
            MergeView::SKIPPED => [...$matches->skipped, ...$matches->empty],
        ];
        if (!isset($people[$name])) {
            $name = $people[MergeView::UNCERTAIN] !== [] ? MergeView::UNCERTAIN : MergeView::CERTAIN;
        }
        $pageCount = max(1, (int)ceil(count($people[$name]) / self::ROWS[$name]));
        $page = min(max(1, $page), $pageCount);

        $filePeople = $this->personDescriber->describePlan($draft->file, $draft->filePeople);
        $treePeople = $this->personDescriber->describeTree($draft->tree, $draft->treePeople);
        $rows = [];
        foreach (array_slice($people[$name], ($page - 1) * self::ROWS[$name], self::ROWS[$name]) as $id) {
            $match = $matches->certain[$id] ?? null;
            $candidates = array_map(
                static fn (PersonMatch $candidate): array => ['match' => $candidate, 'other' => $treePeople[$candidate->uid]],
                $matches->uncertain[$id] ?? []
            );
            $decision = $draft->decisions->people[$id] ?? '';
            // The person does not exist or is already somebody else.
            $isRefused = is_int($decision) && $match === null;
            $options = array_column($candidates, 'other');
            if (is_int($decision) && !$isRefused) {
                $options[] = $treePeople[$decision];
            }
            $rows[] = [
                'person' => $filePeople[$id],
                'choice' => $isRefused ? '' : (string)$decision,
                'isRefused' => $isRefused,
                'match' => $match,
                'other' => $match === null ? null : $treePeople[$match->uid],
                'options' => $options,
                'candidates' => $candidates,
                'changes' => $draft->comparison->changes[$id] ?? [],
                'shown' => implode(' ', array_map(
                    static fn (Change $change): string => $change->key . ':' . (int)$change->isDefault(),
                    $draft->comparison->changes[$id] ?? []
                )),
            ];
        }

        return new MergeView($name, array_map(count(...), $people), $rows, $page, $pageCount);
    }

    /**
     * @return array<int, string> Names with the year of birth by uid
     */
    public function buildSuggestions(MergeDraft $draft): array
    {
        return array_map($this->getShortDescription(...), $this->personDescriber->describeTree($draft->tree, $draft->treePeople));
    }

    /**
     * @return array<int|string, string> The same for the people of the file by identifier
     */
    public function describeFile(MergeDraft $draft): array
    {
        return array_map($this->getShortDescription(...), $this->personDescriber->describePlan($draft->file, $draft->filePeople));
    }

    /**
     * @param Description $person
     */
    private function getShortDescription(array $person): string
    {
        return trim($person['name'] . ' ' . ($person['birth'] === '' ? '' : '(' . $person['birth'] . ')'));
    }

    /**
     * Returns the names of people for whom the merge would do something else than before.
     *
     * @param array<int|string, string> $before Result of {@see MergeDraft::getHashes()}
     * @return list<string>
     */
    public function findChanged(MergeDraft $draft, array $before): array
    {
        $hashes = $draft->getHashes();
        $changed = array_filter(
            array_keys($draft->filePeople),
            static fn (int|string $id): bool => ($hashes[$id] ?? '') !== ($before[$id] ?? '')
        );
        $people = $this->personDescriber->describePlan($draft->file, $draft->filePeople);

        return array_values(array_map(static fn (int|string $id): string => $people[$id]['name'], $changed));
    }

    /**
     * What the user has to look at comes first: different values, then new values.
     *
     * @return list<int|string>
     */
    private function sortByImportance(MergeDraft $draft): array
    {
        $ids = [[], [], []];
        foreach ($draft->comparison->changes as $id => $changes) {
            $hasDifference = array_filter($changes, static fn (Change $change): bool => $change->kind === ChangeKind::Difference) !== [];
            $ids[$hasDifference ? 0 : ($changes === [] ? 2 : 1)][] = $id;
        }

        return array_merge(...$ids);
    }
}
