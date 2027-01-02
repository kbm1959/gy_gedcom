<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Import;

use KBM\GyGedcom\Gedcom\GedcomDocument;
use KBM\GyGedcom\Gedcom\GedcomNode;
use KBM\GyGedcom\Gedcom\Message;

/**
 * Takes the links to photos from a second GEDCOM file of the same family tree
 *
 * Some programs write the data to a GEDCOM 5.5.1 file without any photos, and the photos to a GEDZIP file (.gdz). Only the
 * GEDCOM 7 file in there tells who is in the photos. Nothing else of this file is used.
 */
final class MediaLinks
{
    /** Prefix of the identifiers, because the same ones may have another meaning in the first file */
    private const ID_PREFIX = 'media:';

    private GedcomDocument $document;
    private GedcomDocument $links;
    /** @var array<string, GedcomNode> Used photos by their new identifier */
    private array $mediaRecords = [];
    /** @var array<string, list<GedcomNode>>|null People of the first file by name and date of birth */
    private ?array $peopleByName = null;

    /**
     * Adds the links to the people and families of the first file. A file with links of its own is not changed.
     *
     * @return array{document:GedcomDocument, messages:list<Message>}
     */
    public function add(GedcomDocument $document, GedcomDocument $links): array
    {
        $this->document = $document;
        $this->links = $links;
        $this->mediaRecords = [];
        $this->peopleByName = null;
        $owners = [...$document->getRecords('INDI'), ...$document->getRecords('FAM')];
        foreach ($owners as $owner) {
            if ($this->findMedia($owner) !== []) {
                return ['document' => $document, 'messages' => []];
            }
        }

        $messages = [];
        foreach ([...$links->getRecords('INDI'), ...$links->getRecords('FAM')] as $record) {
            $media = $this->findMedia($record);
            if ($media === []) {
                continue;
            }
            $owner = $record->tag === 'INDI' ? $this->findPerson($record) : $this->findFamily($record);
            if ($owner === null) {
                $messages[] = new Message('mediaOwner', 0, $record->tag === 'INDI' ? $this->getName($record) : $this->describeFamily($record));
                continue;
            }
            // The main photo is the first one in genealogy.
            usort($media, fn (GedcomNode $one, GedcomNode $two): int => $this->isMainPhoto($two) <=> $this->isMainPhoto($one));
            foreach ($media as $link) {
                $owner->children[] = $this->copyLink($link);
            }
        }

        return [
            'document' => new GedcomDocument([...$document->records, ...array_values($this->mediaRecords)], $document->encoding, $document->lineCount, $document->messages),
            'messages' => $messages,
        ];
    }

    /**
     * @return list<GedcomNode> All lines OBJE of a record, also those at its events
     */
    private function findMedia(GedcomNode $parent): array
    {
        $media = [];
        foreach ($parent->children as $node) {
            array_push($media, ...($node->tag === 'OBJE' ? [$node] : $this->findMedia($node)));
        }

        return $media;
    }

    private function isMainPhoto(GedcomNode $link): bool
    {
        return str_contains($link->getValue('_MULTIMEDIA_USES'), '_PRIMARY_IMAGE') || strtoupper($link->getValue('_PRIM')) === 'Y';
    }

    private function copyLink(GedcomNode $link): GedcomNode
    {
        if ($link->pointer === '') {
            return $this->copy($link);
        }
        $record = $this->links->find($link->pointer, 'OBJE');
        $id = self::ID_PREFIX . $link->pointer;
        if ($record !== null) {
            $this->mediaRecords[$id] ??= $this->copy($record, $id);
        }
        $copy = new GedcomNode('OBJE', '', '', $id);
        $title = $link->getValue('TITL');
        if ($title !== '') {
            $copy->add('_TITLE', $title);
        }

        return $copy;
    }

    /**
     * Copies a line without its number, which would be wrong for the first file.
     */
    private function copy(GedcomNode $node, string $id = ''): GedcomNode
    {
        $copy = new GedcomNode($node->tag, $node->value, $id);
        foreach ($node->children as $child) {
            $note = $child->pointer === '' ? null : $this->links->find($child->pointer, 'SNOTE') ?? $this->links->find($child->pointer, 'NOTE');
            if ($note !== null) {
                $copy->add('NOTE', $note->value);
            } elseif ($child->pointer === '') {
                $copy->children[] = $this->copy($child);
            }
        }

        return $copy;
    }

    /**
     * Finds the same person by identifier and name. If the program has given new identifiers, name and date of birth have to
     * be unique.
     */
    private function findPerson(GedcomNode $person): ?GedcomNode
    {
        $sameId = $this->document->find($person->id, 'INDI');
        $name = $this->getName($person);
        if ($sameId !== null && $this->getName($sameId) === $name) {
            return $sameId;
        }
        if ($this->peopleByName === null) {
            $this->peopleByName = [];
            foreach ($this->document->getRecords('INDI') as $record) {
                $this->peopleByName[$this->getKey($record)][] = $record;
            }
        }
        $matches = $name === '' || $person->getValue('BIRT', 'DATE') === '' ? [] : $this->peopleByName[$this->getKey($person)] ?? [];

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function findFamily(GedcomNode $family): ?GedcomNode
    {
        $couple = [];
        foreach ($family->all('HUSB', 'WIFE') as $partner) {
            $person = $this->links->find($partner->pointer, 'INDI');
            $person = $person === null ? null : $this->findPerson($person);
            if ($person === null) {
                return null;
            }
            $couple[] = $person->id;
        }
        sort($couple);
        $sameId = $this->document->find($family->id, 'FAM');
        foreach ($couple === [] ? [] : [...($sameId === null ? [] : [$sameId]), ...$this->document->getRecords('FAM')] as $record) {
            $partners = array_map(static fn (GedcomNode $partner): string => $partner->pointer, $record->all('HUSB', 'WIFE'));
            sort($partners);
            if ($partners === $couple) {
                return $record;
            }
        }

        return null;
    }

    private function describeFamily(GedcomNode $family): string
    {
        $names = [];
        foreach ($family->all('HUSB', 'WIFE') as $partner) {
            $person = $this->links->find($partner->pointer, 'INDI');
            $names[] = $person === null ? '?' : $this->getName($person);
        }

        return implode(' + ', $names) ?: '@' . $family->id . '@';
    }

    private function getKey(GedcomNode $person): string
    {
        return $this->getName($person) . '|' . strtoupper($person->getValue('BIRT', 'DATE'));
    }

    /**
     * Returns the name without the marks of the surname. Some programs leave them out in one of the files if it is empty.
     */
    private function getName(GedcomNode $person): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace('/', ' ', $person->getValue('NAME'))) ?? '');
    }
}
