<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Reads GEDCOM files of the versions 5.5, 5.5.1 and 5.5.5
 *
 * Small mistakes, which many programs make, are corrected and reported. Only a file that is no GEDCOM 5 file is refused.
 */
final class GedcomParser
{
    private const LINE = '/^\s*(\d{1,2})\s+(?:@([^@\s][^@]*)@\s+)?([A-Za-z0-9_]+)(?: (.*))?$/su';
    private const POINTER = '/^\s*@([^@#\s][^@]*)@\s*$/u';

    public function __construct(private readonly TextDecoder $textDecoder)
    {
    }

    /**
     * @param bool $isVersion7Allowed Only for the links to photos: the meaning of other data has changed in version 7
     * @throws GedcomException if the content is no GEDCOM 5 file
     */
    public function parse(string $content, bool $isVersion7Allowed = false): GedcomDocument
    {
        if (str_starts_with($content, "PK\x03\x04")) {
            throw new GedcomException('error.zip');
        }
        ['text' => $text, 'encoding' => $encoding, 'messages' => $messages] = $this->textDecoder->decode($content);
        unset($content);
        if (preg_match('/^\s*0\s+HEAD\b/', $text) !== 1) {
            throw new GedcomException('error.noGedcom');
        }

        /** @var list<GedcomNode> $records */
        $records = [];
        /** @var array<int, GedcomNode> $path The current line of each level */
        $path = [];
        $ids = [];
        $lineNumber = 0;
        $hasTrailer = false;
        $offset = 0;
        $length = strlen($text);
        // Reading line by line needs much less memory than splitting the whole text.
        while ($offset < $length) {
            $lineLength = strcspn($text, "\r\n", $offset);
            $line = substr($text, $offset, $lineLength);
            $offset += $lineLength;
            $offset += substr($text, $offset, 2) === "\r\n" ? 2 : 1;
            $lineNumber++;
            if (trim($line) === '') {
                continue;
            }

            $lastLevel = array_key_last($path) ?? -1;
            if (preg_match(self::LINE, $line, $matches) !== 1 || (int)$matches[1] > $lastLevel + 2) {
                // Usually a line break inside a text, which should have been written as CONT
                $messages[] = new Message('invalidLine', $lineNumber, mb_substr(trim($line), 0, 80));
                $path[$lastLevel]->value .= "\n" . $line;
                continue;
            }
            if ($hasTrailer) {
                $messages[] = new Message('afterTrailer', $lineNumber);
                break;
            }

            $level = (int)$matches[1];
            $tag = strtoupper($matches[3]);
            $value = $matches[4] ?? '';
            if ($level > $lastLevel + 1) {
                $messages[] = new Message('levelSkipped', $lineNumber, mb_substr(trim($line), 0, 80));
            }
            // The line belongs to the last line with a lower level, even if a level is missing in between.
            while ($path !== [] && array_key_last($path) >= $level) {
                array_pop($path);
            }
            $parent = $path === [] ? null : $path[array_key_last($path)];
            if ($parent !== null && ($tag === 'CONC' || $tag === 'CONT')) {
                $parent->value .= ($tag === 'CONT' ? "\n" : '') . $value;
                continue;
            }
            if ($parent === null && $tag === 'TRLR') {
                $hasTrailer = true;
                $path = [$level => new GedcomNode($tag)];
                continue;
            }

            $id = trim($matches[2] ?? '');
            $pointer = $parent !== null && preg_match(self::POINTER, $value, $pointerMatches) === 1 ? trim($pointerMatches[1]) : '';
            $node = new GedcomNode($tag, $pointer === '' ? $value : '', $id, $pointer, $lineNumber);
            $path[$level] = $node;
            if ($parent !== null) {
                $parent->children[] = $node;
                continue;
            }
            if ($id !== '' && isset($ids[$id])) {
                $messages[] = new Message('duplicateId', $lineNumber, '@' . $id . '@');
            }
            $ids[$id] = true;
            $records[] = $node;
        }
        if (!$hasTrailer) {
            $messages[] = new Message('noTrailer', $lineNumber);
        }

        foreach ($records as $record) {
            $this->unescape($record);
        }
        $document = new GedcomDocument($records, $encoding, $lineNumber, $messages);
        if (!$isVersion7Allowed && (int)$document->getVersion() >= 7) {
            throw new GedcomException('error.version', $document->getVersion());
        }

        return $document;
    }

    /**
     * "@" is written twice in GEDCOM files. This has to wait until continued lines are complete.
     */
    private function unescape(GedcomNode $node): void
    {
        if (str_contains($node->value, '@@')) {
            $node->value = str_replace('@@', '@', $node->value);
        }
        foreach ($node->children as $child) {
            $this->unescape($child);
        }
    }
}
