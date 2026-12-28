<?php

declare(strict_types=1);

namespace KBM\GyGedcom\Tree;

use TYPO3\CMS\Core\Crypto\HashService;

/**
 * Identifies a family tree in exported files without telling anything about it or the website
 */
final class TreeKey
{
    private const LENGTH = 8;

    public function __construct(private readonly HashService $hashService)
    {
    }

    /**
     * @param int $folder Main folder of the family tree
     */
    public function get(int $folder): string
    {
        return substr($this->hashService->hmac((string)$folder, self::class), 0, self::LENGTH);
    }
}
