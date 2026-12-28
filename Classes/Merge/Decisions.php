<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * What the user decided about the people and values of a file. Everything else follows the defaults.
 */
final class Decisions
{
    public const NEW = 'new';
    public const SKIP = 'skip';

    /** @var array<int|string, int|string> Uid of the same person in the family tree, NEW or SKIP, by identifier in the file */
    public array $people = [];
    /** @var array<int|string, array<string, bool>> Whether a value of the file is used, by identifier and key of the change */
    public array $fields = [];
    /** Whether new people are added if the user decided nothing else */
    public bool $withNewPeople = true;
    /** Whether uncertain people are left out if the user decided nothing else */
    public bool $skipUncertain = false;

    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        $decisions = new self();
        if (is_array($data)) {
            $decisions->people = $data['people'] ?? [];
            $decisions->fields = $data['fields'] ?? [];
            $decisions->withNewPeople = $data['withNewPeople'] ?? true;
            $decisions->skipUncertain = $data['skipUncertain'] ?? false;
        }

        return $decisions;
    }

    public function toJson(): string
    {
        return json_encode(get_object_vars($this), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Reads the rows of a submitted page. Each row contains one person of the file and the changes shown there.
     *
     * @param array<mixed> $rows
     */
    public function addRows(array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || $row['id'] === '') {
                continue;
            }
            $id = $row['id'];
            $choice = is_string($row['as'] ?? null) ? $row['as'] : '';
            // A person selected by hand takes precedence, for example "#991 John Kennedy".
            if (is_string($row['other'] ?? null) && preg_match('/^\s*#?(\d{1,10})\b/', $row['other'], $matches) === 1) {
                $choice = $matches[1];
            }
            if (in_array($choice, [self::NEW, self::SKIP], true)) {
                $this->people[$id] = $choice;
            } elseif (ctype_digit($choice) && (int)$choice > 0) {
                $this->people[$id] = (int)$choice;
            } else {
                unset($this->people[$id]);
            }

            $taken = is_array($row['take'] ?? null) ? $row['take'] : [];
            foreach (is_array($row['shown'] ?? null) ? $row['shown'] : [] as $key => $isDefault) {
                $isTaken = isset($taken[$key]);
                if ($isTaken === ($isDefault === '1')) {
                    unset($this->fields[$id][$key]);
                } else {
                    $this->fields[$id][$key] = $isTaken;
                }
            }
            if (($this->fields[$id] ?? null) === []) {
                unset($this->fields[$id]);
            }
        }
    }

    /**
     * @return array<int|string, int|null> Uid of the same person, or null if it is nobody in the family tree
     */
    public function getMatches(): array
    {
        return array_map(static fn (int|string $decision): ?int => is_int($decision) ? $decision : null, $this->people);
    }
}
