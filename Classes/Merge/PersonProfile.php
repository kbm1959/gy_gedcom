<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Merge;

/**
 * What is needed to recognize a person, in the same form for the file and the family tree
 */
final class PersonProfile
{
    /** @var int|string|null Key of the father */
    public int|string|null $father = null;
    /** @var int|string|null Key of the mother */
    public int|string|null $mother = null;
    /** @var array<int|string, int|string> Keys of partners and of the other parents of the children */
    public array $partners = [];
    /** @var array<int|string, int|string> */
    public array $children = [];

    /**
     * @param int|string $key Uid in the family tree or identifier in the file
     * @param string $sex "m", "f" or empty if unknown
     * @param list<string> $givenNames See {@see NameComparer::splitGivenName()}
     * @param string $surname Name at birth, see {@see NameComparer::normalizeSurname()}
     * @param list<string> $otherSurnames Married names and further names, for example after an immigration
     * @param int $link Uid of the person in the family tree, if the file proves it
     * @param int $hint Uid of the person in the family tree, if it is only likely
     */
    public function __construct(
        public readonly int|string $key,
        public readonly string $sex,
        public readonly array $givenNames,
        public readonly string $surname,
        public array $otherSurnames,
        public readonly ?EventDate $birth,
        public readonly ?EventDate $baptism,
        public readonly ?EventDate $death,
        public readonly ?EventDate $burial,
        public readonly string $birthPlace,
        public readonly string $deathPlace,
        public readonly int $link = 0,
        public int $hint = 0
    ) {
    }

    /**
     * @return list<string>
     */
    public function getSurnames(): array
    {
        return array_values(array_unique(array_filter([$this->surname, ...$this->otherSurnames], static fn (string $name): bool => $name !== '')));
    }

    /**
     * Returns whether nobody could tell who this is, not even with a date.
     */
    public function isEmpty(): bool
    {
        return $this->givenNames === [] && $this->getSurnames() === [] && $this->getRelatives() === [];
    }

    /**
     * @return list<int|string>
     */
    public function getRelatives(): array
    {
        return array_values(array_filter([$this->father, $this->mother, ...$this->partners, ...$this->children], static fn (int|string|null $key): bool => $key !== null));
    }
}
