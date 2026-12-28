<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Gedcom;

/**
 * Finds out the character set of a GEDCOM file and converts the content to UTF-8
 *
 * Many programs name the wrong character set in the file, therefore the content decides in case of doubt.
 */
final class TextDecoder
{
    private const WINDOWS = 'Windows-1252';

    /** Names used in the line "1 CHAR", in upper case */
    private const ICONV_NAMES = [
        'ANSI' => self::WINDOWS,
        'WINDOWS-1252' => self::WINDOWS,
        'CP1252' => self::WINDOWS,
        'WINDOWS-1250' => 'Windows-1250',
        'WINDOWS-1251' => 'Windows-1251',
        'ISO-8859-1' => self::WINDOWS,
        'ISO8859-1' => self::WINDOWS,
        'LATIN1' => self::WINDOWS,
        'ISO-8859-15' => 'ISO-8859-15',
        'IBMPC' => 'CP850',
        'IBM' => 'CP850',
        'MSDOS' => 'CP850',
        'MACINTOSH' => 'MACINTOSH',
    ];

    public function __construct(private readonly AnselDecoder $anselDecoder)
    {
    }

    /**
     * @return array{text:string, encoding:string, messages:list<Message>}
     */
    public function decode(string $content): array
    {
        $utf16 = match (true) {
            str_starts_with($content, "\xFF\xFE"), str_starts_with($content, "0\0") => 'UTF-16LE',
            str_starts_with($content, "\xFE\xFF"), str_starts_with($content, "\0" . '0') => 'UTF-16BE',
            default => '',
        };
        if ($utf16 !== '') {
            $text = mb_convert_encoding($content, 'UTF-8', $utf16);

            return $this->result(str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text, $utf16);
        }
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
            if (mb_check_encoding($content, 'UTF-8')) {
                return $this->result($content, 'UTF-8');
            }
        }

        $declared = preg_match('/^\s*1\s+CHAR\s+([^\r\n]+)/mi', substr($content, 0, 20000), $matches) === 1
            ? strtoupper(trim($matches[1]))
            : '';
        if (preg_match('/[\x80-\xFF]/', $content) !== 1) {
            // The first 128 characters are the same in all these character sets.
            return $this->result($content, $declared === '' ? 'ASCII' : $declared);
        }

        $isUtf8 = mb_check_encoding($content, 'UTF-8');
        if ($isUtf8) {
            $isExpected = in_array($declared, ['UTF-8', 'UTF8', 'UNICODE', ''], true);
            return $this->result($content, 'UTF-8', $isExpected ? [] : [new Message('wrongEncoding', 0, $declared . ' → UTF-8')]);
        }
        if ($declared === 'ANSEL') {
            return $this->result($this->anselDecoder->decode($content), 'ANSEL');
        }

        $encoding = self::ICONV_NAMES[str_replace(['IBM-PC', 'IBM PC'], 'IBMPC', $declared)] ?? null;
        $messages = [];
        if ($encoding === null) {
            $encoding = self::WINDOWS;
            $messages[] = new Message('wrongEncoding', 0, ($declared ?: '?') . ' → ' . $encoding);
        }

        return $this->result($this->convert($content, $encoding), $encoding, $messages);
    }

    /**
     * Bytes that do not exist in the character set become a replacement character instead of ending the text.
     */
    private function convert(string $content, string $encoding): string
    {
        $characters = [];
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $character = @iconv($encoding, 'UTF-8', chr($byte));
            $characters[chr($byte)] = $character === false || $character === '' ? "\u{FFFD}" : $character;
        }

        return strtr($content, $characters);
    }

    /**
     * @param list<Message> $messages
     * @return array{text:string, encoding:string, messages:list<Message>}
     */
    private function result(string $text, string $encoding, array $messages = []): array
    {
        $damaged = substr_count($text, "\u{FFFD}");
        if ($damaged > 0) {
            $messages[] = new Message('damagedCharacters', 0, (string)$damaged);
        }

        return ['text' => $text, 'encoding' => $encoding, 'messages' => $messages];
    }
}
