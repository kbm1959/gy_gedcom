<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * Compares names in spite of different spellings: "Schön" and "Schoen", "Meyer" and "Maier", "Hans" and "Johannes"
 */
final class NameComparer
{
    /** Similarity from which on two names count as the same */
    public const SAME = 0.85;

    /** Given names that are used for the same person, in German, English, French and Latin */
    private const VARIANTS = [
        'johann johannes hans hannes johan john jean joannes jan giovanni jack hennes johnny ivan juan',
        'johanna hanna hannah hanne joanna johannetta jane joan jeanne',
        'jakob jacob jacques jacobus james jim jimmy jack',
        'georg george jörg jürgen georgius joerg',
        'heinrich henry henri heinz heiner henricus hendrik harry hein',
        'wilhelm william willi willy guillaume bill billy will wim guilelmus',
        'wilhelmina wilhelmine minna mina helmine',
        'karl carl charles carolus charlie',
        'karoline caroline karolina carolina carola lina line',
        'friedrich fritz frederick frederik frederic fred fridericus',
        'friederike frederike rike frederica',
        'franz francis francois franciscus frank',
        'franziska francisca frances francoise fanny',
        'josef joseph josephus sepp jupp joe',
        'josefine josephine josefa josepha',
        'elisabeth elizabeth elisabetha elsbeth else elsa ilse lisbeth lisa liesel liesbeth betty beth bettina elise eliza lieselotte bess',
        'margarethe margarete margaretha margareta margaret margret gretel greta grete gretchen marguerite maggie peggy margarita marga',
        'katharina catharina katharine catherine katherine kathrin katrin käthe kate kathleen cathrin catharine trina kathy',
        'maria marie mary maire mariechen',
        'magdalena magdalene lena lene madeleine leni magda',
        'helena helene lena lene ellen helen leni',
        'anna anne ann änni anni annie ännchen antje anneke',
        'barbara bärbel babette',
        'gertrud gertrude gertraud trude traudel gerta gertrudis',
        'theresia therese teresa theresa resi',
        'susanna susanne susan suzanne suse susie',
        'christina christine christiana christiane kristina kristine stine tina',
        'christian christianus kristian christ',
        'christoph christopher christophorus chris',
        'nikolaus nicolaus niklas klaus claus nicolas nicholas nikolas nick',
        'peter petrus pierre pitter pete',
        'paul paulus paulinus',
        'matthias mathias matthäus matthew mathieu matz theis thies hias mathis',
        'michael michel michaelis mike',
        'anton antonius anthony toni antoine tony',
        'andreas andrew andre andres andy',
        'philipp philip philippe phillip phil philippus',
        'stefan stephan stephen steffen stephanus steven etienne steve',
        'ludwig louis ludovicus lutz lewis luis',
        'luise louise louisa ludovica',
        'robert bob bobby robertus rupert ruprecht rob',
        'richard dick rick',
        'eduard edward edouard ted teddy ed',
        'edmund edmond ted',
        'theodor theodore ted teddy',
        'albert albrecht adalbert bert al',
        'alois aloys aloysius',
        'laurentius lorenz laurenz lawrence larry',
        'leonhard leonard leonhardt',
        'bernhard bernard bernhardt bernd bernardus',
        'eva eve evi',
        'dorothea dorothee dorothy dora doris',
        'sofia sofie sophia sophie',
        'veronika veronica vroni',
        'ottilie ottilia tilly',
        'walter walther walt',
        'günter günther gunther',
        'rudolf rudolph rudi',
        'gerhard gerard gerhardt gerd',
        'konrad conrad kurt curt',
        'klara clara claire',
        'jakobine jacobine jacqueline',
        'patrick paddy pat',
        'patricia pat patty',
        'thomas tom tommy',
        'daniel dan danny',
        'alexander alex sascha',
        'charlotte karlotta carlotta lotte lotti',
        'ursula ulla uschi',
        'moritz maurice mauritius',
        'eugen eugene',
        'emil emile',
        'agnes agnese',
        'cäcilia cecilia zäzilia cilli',
    ];

    private const UNKNOWN = ['nn', 'unbekannt', 'unbekannte', 'unbekannter', 'unknown', 'unkown', 'unnamed', 'living', 'private', 'lebend', 'infant', 'totgeburt'];
    private const PARTICLES = ['von', 'van', 'vom', 'der', 'de', 'den', 'dem', 'zu', 'zur', 'zum', 'la', 'le', 'du', 'di', 'da', 'of', 'the', 'und', 'and', 'geb', 'geborene'];
    /** Sounds of the consonants, similar to the Cologne phonetics. Vowels and "h" are left out. */
    private const SOUNDS = [
        'b' => '1', 'p' => '1', 'd' => '2', 't' => '2', 'f' => '3', 'v' => '3', 'w' => '3', 'c' => '4', 'g' => '4', 'k' => '4',
        'q' => '4', 'x' => '48', 'l' => '5', 'm' => '6', 'n' => '6', 'r' => '7', 's' => '8', 'z' => '8',
    ];

    private readonly \Transliterator $transliterator;
    /** @var array<string, array<int, true>> Numbers of the groups by name */
    private array $variants = [];
    /** @var array<string, float> */
    private array $similarities = [];

    public function __construct()
    {
        $this->transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; Lower')
            ?? throw new \RuntimeException('The PHP extension intl does not work.', 1798480001);
        foreach (self::VARIANTS as $group => $names) {
            foreach (explode(' ', $names) as $name) {
                $this->variants[$this->fold($name)][$group] = true;
            }
        }
    }

    /**
     * Returns a spelling without accents, in which "ä" and "ae" are the same.
     */
    public function fold(string $text): string
    {
        return strtr((string)$this->transliterator->transliterate($text), ['ae' => 'a', 'oe' => 'o', 'ue' => 'u']);
    }

    /**
     * Leaves only letters and numbers, so different spaces, commas or accents are no change.
     */
    public function normalize(string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', $this->fold($text)) ?? '';
    }

    /**
     * Programs write a different number of parts, for example "Boston" and "Boston, Suffolk, MA, USA", or use other
     * characters, for example "Washington D.C." and "Washington, DC".
     */
    public function isSamePlace(string $one, string $two): bool
    {
        return $this->normalize($one) === $this->normalize($two)
            || $this->normalize(explode(',', $one)[0]) === $this->normalize(explode(',', $two)[0]);
    }

    /**
     * @return list<string>
     */
    public function splitGivenName(string $name): array
    {
        $parts = $this->split($name);
        if (implode('', $parts) === 'nn') {
            return [];
        }

        return array_values(array_unique(array_diff($parts, self::UNKNOWN)));
    }

    /**
     * Returns the surname without additions like "von", or an empty text if it is unknown.
     */
    public function normalizeSurname(string $name): string
    {
        $parts = $this->split($name);
        if (implode('', $parts) === 'nn') {
            return '';
        }
        $parts = array_diff($parts, self::UNKNOWN);

        return implode(' ', array_diff($parts, self::PARTICLES) ?: $parts);
    }

    /**
     * @return list<string>
     */
    private function split(string $text): array
    {
        return preg_split('/[^a-z0-9]+/', $this->fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Returns a key that is the same for most spellings of a name.
     */
    public function getSoundKey(string $name): string
    {
        $key = '';
        $last = '';
        foreach (str_split($name) as $letter) {
            $sound = self::SOUNDS[$letter] ?? '';
            if ($sound !== '' && $sound !== $last) {
                $key .= $sound;
            }
            $last = $sound;
        }

        return $key === '' ? $name : $key;
    }

    /**
     * Returns keys for the search, at least one of them is the same for names that are similar.
     *
     * @return list<string>
     */
    public function getGivenNameKeys(string $name): array
    {
        $groups = array_keys($this->variants[$name] ?? []);

        return [$this->getSoundKey($name), ...array_map(static fn (int $group): string => '#' . $group, $groups)];
    }

    /**
     * Returns how similar two single names are, from 0 to 1.
     */
    public function compare(string $one, string $two): float
    {
        if ($one === $two) {
            return 1.0;
        }
        $key = $one < $two ? $one . '|' . $two : $two . '|' . $one;

        return $this->similarities[$key] ??= $this->calculateSimilarity($one, $two);
    }

    private function calculateSimilarity(string $one, string $two): float
    {
        $length = max(strlen($one), strlen($two));
        if ($length > 100 || $one === '' || $two === '') {
            return 0.0;
        }
        $ratio = 1 - levenshtein($one, $two) / $length;
        if ($ratio >= 0.5 && $length >= 4 && $this->getSoundKey($one) === $this->getSoundKey($two)) {
            return 0.9;
        }

        // Spelling mistakes are rare at the beginning: "Eisen" and "Leisen" are different names.
        $isSameStart = $one[0] === $two[0] || (self::SOUNDS[$one[0]] ?? '1') === (self::SOUNDS[$two[0]] ?? '2');

        return $isSameStart && $length >= 5 && $ratio >= 0.8 ? 0.85 : $ratio * 0.8;
    }

    /**
     * @param list<string> $one Result of {@see self::splitGivenName()}
     * @param list<string> $two
     * @return float|null From 0 to 1, null if one of the names is unknown
     */
    public function compareGivenNames(array $one, array $two): ?float
    {
        if ($one === [] || $two === []) {
            return null;
        }
        // "Karl-Heinz" and "Karlheinz"
        $joined = $this->compare(implode('', $one), implode('', $two));
        if ($joined === 1.0) {
            return 1.0;
        }
        if (count($one) > count($two)) {
            [$one, $two] = [$two, $one];
        }
        $total = 0.0;
        $left = $two;
        foreach ($one as $name) {
            $best = 0.0;
            $bestIndex = null;
            foreach ($left as $index => $other) {
                $similarity = $this->compareGivenName($name, $other);
                if ($similarity > $best) {
                    [$best, $bestIndex] = [$similarity, $index];
                }
            }
            if ($bestIndex !== null && $best >= 0.6) {
                $total += $best;
                unset($left[$bestIndex]);
            }
        }
        // "Johann" and "Johann Peter" may be the same person, "Johann Peter" and "Johann Paul" are usually brothers.
        $similarity = $total / count($one);

        return max(count($one) === count($two) ? $similarity : $similarity * 0.95, $joined >= 0.9 ? $joined : 0.0);
    }

    private function compareGivenName(string $one, string $two): float
    {
        if ($one === $two) {
            return 1.0;
        }
        if (strlen($one) === 1 || strlen($two) === 1) {
            return $one[0] === $two[0] ? 0.7 : 0.0;
        }
        if (array_intersect_key($this->variants[$one] ?? [], $this->variants[$two] ?? []) !== []) {
            return 0.95;
        }

        return $this->compare($one, $two);
    }

    /**
     * @param list<string> $one Results of {@see self::normalizeSurname()}
     * @param list<string> $two
     */
    public function compareSurnames(array $one, array $two): ?float
    {
        $best = null;
        foreach ($one as $first) {
            foreach ($two as $second) {
                $similarity = $this->compare($first, $second);
                if ($similarity < self::SAME && array_intersect(explode(' ', $first), explode(' ', $second)) !== []) {
                    // One part of a double name
                    $similarity = self::SAME;
                }
                $best = max($best ?? 0.0, $similarity);
            }
        }

        return $best;
    }
}
