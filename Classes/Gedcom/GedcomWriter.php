<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Writes records as text of a GEDCOM file in UTF-8, the opposite of the GedcomParser
 */
final class GedcomWriter
{
    /** A line may have 255 characters including level, identifier and tag */
    private const MAX_VALUE_LENGTH = 200;
    private const LINE_END = "\r\n";

    /**
     * @param list<GedcomNode> $records All records without the last line TRLR
     */
    public function write(array $records, GedcomVersion $version): string
    {
        // The mark for UTF-8 is mandatory in version 5.5.5. Some programs can not read older versions with it.
        $lines = [$version === GedcomVersion::V555 ? "\u{FEFF}" : ''];
        foreach ($records as $record) {
            $this->addLines($lines, $record, 0);
        }
        $lines[] = '0 TRLR' . self::LINE_END;

        return implode('', $lines);
    }

    /**
     * @param list<string> $lines
     */
    private function addLines(array &$lines, GedcomNode $node, int $level): void
    {
        $start = $level . ($node->id === '' ? '' : ' @' . $node->id . '@') . ' ' . $node->tag;
        if ($node->pointer !== '') {
            $lines[] = $start . ' @' . $node->pointer . '@' . self::LINE_END;
        } else {
            foreach (explode("\n", $this->clean($node->value)) as $number => $text) {
                $tag = $number === 0 ? $start : ($level + 1) . ' CONT';
                foreach ($this->split($text) as $part) {
                    $lines[] = $tag . ($part === '' ? '' : ' ' . $part) . self::LINE_END;
                    $tag = ($level + 1) . ' CONC';
                }
            }
        }
        foreach ($node->children as $child) {
            $this->addLines($lines, $child, $level + 1);
        }
    }

    private function clean(string $text): string
    {
        $text = mb_scrub(str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text), 'UTF-8');
        $text = preg_replace(['/[\x00-\x09\x0B-\x1F\x7F]/', '/ +$/m'], '', $text) ?? '';

        return str_replace('@', '@@', trim($text));
    }

    /**
     * Splits long texts. Many programs remove spaces at the ends of a line, so both ends have to be other characters.
     *
     * @return list<string>
     */
    private function split(string $text): array
    {
        if (strlen($text) <= self::MAX_VALUE_LENGTH) {
            return [$text];
        }
        $parts = [];
        $characters = mb_str_split($text);
        while (count($characters) > self::MAX_VALUE_LENGTH) {
            $length = self::MAX_VALUE_LENGTH;
            while ($length > 1 && array_intersect([$characters[$length - 1], $characters[$length]], [' ', '@']) !== []) {
                $length--;
            }
            $parts[] = implode('', array_splice($characters, 0, $length));
        }
        $parts[] = implode('', $characters);

        return $parts;
    }
}
