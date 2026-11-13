<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * What the database host reported about its free disk: the free bytes, or why there is no figure.
 */
final readonly class DiskMeasurement
{
    /**
     * @param  ?int  $freeBytes  Free bytes on the filesystem that holds the data; null when unknown.
     * @param  string  $detail  Where it was measured, or why it could not be.
     */
    private function __construct(
        public ?int $freeBytes,
        public string $detail,
    ) {}

    /**
     * A figure the host reported.
     *
     * @param  int  $freeBytes  Free bytes, zero or more.
     * @param  string  $where  Where it was measured.
     */
    public static function measured(int $freeBytes, string $where): self
    {
        return new self(max(0, $freeBytes), $where);
    }

    /**
     * No figure.
     *
     * @param  string  $reason  Why, and what a person does about it.
     */
    public static function unknown(string $reason): self
    {
        return new self(null, $reason);
    }
}
