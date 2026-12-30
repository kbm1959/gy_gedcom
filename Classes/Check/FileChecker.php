<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Check;

use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\Message;
use KBM\GyGedcom\Import\ImportPlan;
use KBM\GyGedcom\Import\ImportPlanBuilder;
use KBM\GyGedcom\Import\RecordDraft;

/**
 * Finds problems in a GEDCOM file and describes what the import would do
 */
final class FileChecker
{
    public const MAX_PEOPLE = 100;
    private const MAX_EXAMPLES = 10;
    private const MAX_EXAMPLE_LENGTH = 120;

    /** Messages about data that would get lost or be wrong, all others are only hints */
    private const ERRORS = ['damagedCharacters', 'duplicateId', 'missingRecord', 'ancestorLoop', 'missingFile', 'damagedFile', 'fileType', 'tooManyFiles'];

    private const RECORDS = ['HEAD', 'SUBM', 'SUBN', 'INDI', 'FAM', 'SOUR', 'REPO', 'NOTE', 'OBJE', '_TERM'];

    /** Tags that refer to a record, and the type of this record */
    private const REFERENCES = [
        'FAMC' => 'FAM', 'FAMS' => 'FAM', 'HUSB' => 'INDI', 'WIFE' => 'INDI', 'CHIL' => 'INDI', 'ASSO' => 'INDI',
        'SOUR' => 'SOUR', 'NOTE' => 'NOTE', 'OBJE' => 'OBJE', 'REPO' => 'REPO',
    ];

    /** @var array<string, array{count:int, examples:list<array{line:int, detail:string}>}> */
    private array $messages = [];
    /** @var array<string, true> Identifiers of the sources something in the file refers to */
    private array $usedSources = [];

    public function check(GedcomDocument $document, ImportPlan $plan): CheckResult
    {
        $this->messages = $this->usedSources = [];
        foreach ([...$document->messages, ...$plan->messages] as $message) {
            $this->addMessage($message);
        }
        if (!in_array($document->getVersion(), ['5.5', '5.5.1', '5.5.5'], true)) {
            $this->addMessage(new Message('unknownVersion', 0, $document->getVersion() ?: '?'));
        }
        foreach ($document->records as $record) {
            if (!in_array($record->tag, self::RECORDS, true) && !ImportPlanBuilder::isOwnPlace($record)) {
                $this->addMessage(new Message('unknownRecord', $record->line, $record->tag));
                continue;
            }
            $this->checkReferences($document, $record);
        }
        $this->checkSources($document);
        $this->checkFamilies($document);
        $this->checkAncestors($document);

        $people = $document->getRecords('INDI');

        return new CheckResult(
            [
                'people' => count($people),
                'families' => count($document->getRecords('FAM')),
                'furtherNames' => array_sum(array_map(static fn (RecordDraft $draft): int => count($draft->furtherNames), $plan->people)),
                'events' => array_sum(array_map(static fn (RecordDraft $draft): int => count($draft->events), [...array_values($plan->people), ...$plan->marriages])),
                'places' => count($plan->places),
                'sources' => count($document->getRecords('SOUR')),
                'sourceDetails' => $this->countSourceDetails($plan),
                'notes' => count($document->getRecords('NOTE')),
                'media' => count($plan->media),
            ],
            $this->buildMessages(),
            $this->sortWithoutField($plan),
            array_map(fn (GedcomNode $person): array => $this->describe($document, $person), array_slice($people, 0, self::MAX_PEOPLE))
        );
    }

    private function countSourceDetails(ImportPlan $plan): int
    {
        $count = 0;
        foreach ([...array_values($plan->people), ...$plan->marriages] as $draft) {
            foreach ([$draft, ...$draft->events, ...$draft->furtherNames] as $record) {
                $count += count($record->sourceDetails);
            }
        }

        return $count;
    }

    private function checkReferences(GedcomDocument $document, GedcomNode $parent): void
    {
        foreach ($parent->children as $node) {
            $recordType = self::REFERENCES[$node->tag] ?? null;
            if ($recordType !== null && $node->pointer !== '' && $document->find($node->pointer, $recordType) === null) {
                $this->addMessage(new Message('missingRecord', $node->line, $node->tag . ' @' . $node->pointer . '@'));
            }
            if ($recordType === 'SOUR' && $node->pointer !== '') {
                $this->usedSources[$node->pointer] = true;
            }
            $this->checkReferences($document, $node);
        }
    }

    /**
     * Some programs write a list of sources without saying what they belong to.
     */
    private function checkSources(GedcomDocument $document): void
    {
        foreach ($document->getRecords('SOUR') as $source) {
            if (!isset($this->usedSources[$source->id]) && !ImportPlanBuilder::isOnlyText($source)) {
                $title = $source->getValue('TITL') ?: $source->getValue('ABBR') ?: '@' . $source->id . '@';
                $this->addMessage(new Message('unusedSource', $source->line, $this->shorten($title)));
            }
        }
    }

    private function checkFamilies(GedcomDocument $document): void
    {
        foreach ($document->getRecords('FAM') as $family) {
            $label = '@' . $family->id . '@';
            $sexes = [];
            foreach ($family->all('HUSB', 'WIFE', 'CHIL') as $member) {
                $person = $document->find($member->pointer, 'INDI');
                if ($person === null) {
                    continue;
                }
                $link = $member->tag === 'CHIL' ? 'FAMC' : 'FAMS';
                $families = array_map(static fn (GedcomNode $node): string => $node->pointer, $person->all($link));
                if (!in_array($family->id, $families, true)) {
                    $this->addMessage(new Message('oneSidedLink', $member->line, $label . ' ' . $member->tag . ' ' . $this->getName($person)));
                }
                if ($member->tag !== 'CHIL') {
                    $sexes[] = $person->getValue('SEX');
                }
            }
            $isSameSex = count($sexes) === 2 && $sexes[0] === $sexes[1] && in_array($sexes[0], ['M', 'F'], true);
            if ($isSameSex && $family->first('CHIL') !== null) {
                $this->addMessage(new Message('sameSexParents', $family->line, $label));
            }
        }
        foreach ($document->getRecords('INDI') as $person) {
            $birthFamilies = [];
            foreach ($person->all('FAMC') as $link) {
                $family = $document->find($link->pointer, 'FAM');
                if ($family === null) {
                    continue;
                }
                $children = array_map(static fn (GedcomNode $node): string => $node->pointer, $family->all('CHIL'));
                if (!in_array($person->id, $children, true)) {
                    $this->addMessage(new Message('oneSidedLink', $link->line, $this->getName($person) . ' FAMC @' . $family->id . '@'));
                }
                $kind = strtolower($link->getValue('PEDI'));
                if (in_array($kind, ['adopted', 'foster'], true)) {
                    $this->addMessage(new Message('adoptedOrFoster', $link->line, $this->getName($person) . ' (' . $kind . ')'));
                } else {
                    $birthFamilies[] = $family->id;
                }
            }
            if (count(array_unique($birthFamilies)) > 1) {
                $this->addMessage(new Message('severalParents', $person->line, $this->getName($person)));
            }
        }
    }

    /**
     * Looks for people who are their own ancestor. Lists of ancestors would never end with them.
     */
    private function checkAncestors(GedcomDocument $document): void
    {
        $parents = [];
        foreach ($document->getRecords('FAM') as $family) {
            $couple = array_map(static fn (GedcomNode $node): string => $node->pointer, $family->all('HUSB', 'WIFE'));
            foreach ($family->all('CHIL') as $child) {
                $parents[$child->pointer] = [...($parents[$child->pointer] ?? []), ...$couple];
            }
        }

        // People are removed as soon as all their parents are. Only loops and their descendants are left at the end.
        $children = [];
        $open = [];
        foreach ($parents as $child => $list) {
            $open[$child] = count($list);
            foreach ($list as $parent) {
                $children[$parent][] = $child;
            }
        }
        $done = array_values(array_diff(array_keys($children), array_keys(array_filter($open))));
        while ($done !== []) {
            foreach ($children[array_pop($done)] ?? [] as $child) {
                if (--$open[$child] === 0) {
                    $done[] = $child;
                }
            }
        }
        $left = array_filter($open);
        foreach (array_keys($left) as $id) {
            $person = $document->find((string)$id, 'INDI');
            if ($person !== null && $this->isOwnAncestor((string)$id, $parents)) {
                $this->addMessage(new Message('ancestorLoop', $person->line, $this->getName($person)));
            }
        }
    }

    /**
     * @param array<string, list<string>> $parents
     */
    private function isOwnAncestor(string $id, array $parents): bool
    {
        $seen = [];
        $next = $parents[$id] ?? [];
        while ($next !== []) {
            $ancestor = array_pop($next);
            if ($ancestor === $id) {
                return true;
            }
            if (!isset($seen[$ancestor])) {
                $seen[$ancestor] = true;
                array_push($next, ...($parents[$ancestor] ?? []));
            }
        }

        return false;
    }

    /**
     * @return array{id:string, name:string, sex:string, birth:string, death:string, parents:string, partners:string}
     */
    private function describe(GedcomDocument $document, GedcomNode $person): array
    {
        $parents = $partners = [];
        foreach ($person->all('FAMC', 'FAMS') as $link) {
            foreach ($document->find($link->pointer, 'FAM')?->all('HUSB', 'WIFE') ?? [] as $member) {
                $relative = $document->find($member->pointer, 'INDI');
                if ($relative === null || $relative === $person) {
                    continue;
                }
                if ($link->tag === 'FAMC') {
                    $parents[$relative->id] = $this->getName($relative);
                } else {
                    $partners[$relative->id] = $this->getName($relative);
                }
            }
        }

        return [
            'id' => $person->id,
            'name' => $this->getName($person),
            'sex' => $person->getValue('SEX'),
            'birth' => $this->describeEvent($person, 'BIRT'),
            'death' => $this->describeEvent($person, 'DEAT'),
            'parents' => implode(', ', $parents),
            'partners' => implode(', ', $partners),
        ];
    }

    private function describeEvent(GedcomNode $person, string $event): string
    {
        return implode(', ', array_filter([$person->getValue($event, 'DATE'), $person->getValue($event, 'PLAC')], static fn (string $part): bool => $part !== ''));
    }

    private function getName(GedcomNode $person): string
    {
        $name = $person->getValue('NAME') ?: $person->getValue('NAME', 'GIVN') . ' ' . $person->getValue('NAME', 'SURN');
        $name = trim(preg_replace('/\s+/u', ' ', str_replace('/', ' ', $name)) ?? '');

        return $name === '' ? '@' . $person->id . '@' : $this->shorten($name);
    }

    private function shorten(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($text) > self::MAX_EXAMPLE_LENGTH ? mb_substr($text, 0, self::MAX_EXAMPLE_LENGTH) . '…' : $text;
    }

    private function addMessage(Message $message): void
    {
        $this->messages[$message->key] ??= ['count' => 0, 'examples' => []];
        $this->messages[$message->key]['count']++;
        if (count($this->messages[$message->key]['examples']) < self::MAX_EXAMPLES) {
            $this->messages[$message->key]['examples'][] = ['line' => $message->line, 'detail' => $message->detail];
        }
    }

    /**
     * Groups messages by their kind.
     *
     * @param list<Message> $messages
     * @return list<array{key:string, count:int, isError:bool, examples:list<array{line:int, detail:string}>}>
     */
    public function summarize(array $messages): array
    {
        $this->messages = [];
        array_map($this->addMessage(...), $messages);

        return $this->buildMessages();
    }

    /**
     * @return list<array{key:string, count:int, isError:bool, examples:list<array{line:int, detail:string}>}>
     */
    private function buildMessages(): array
    {
        $messages = [];
        foreach ($this->messages as $key => $message) {
            $messages[] = ['key' => $key, 'isError' => in_array($key, self::ERRORS, true), ...$message];
        }
        usort($messages, static fn (array $a, array $b): int => $b['isError'] <=> $a['isError']);

        return $messages;
    }

    /**
     * @return list<array{path:string, tag:string, isRepeated:bool, count:int, line:int, example:string}>
     */
    private function sortWithoutField(ImportPlan $plan): array
    {
        $entries = array_values($plan->withoutField);
        usort($entries, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $entries;
    }
}
