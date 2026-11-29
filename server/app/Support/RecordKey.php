<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The key a record is known by where its type is named by a key and has no public id, as a profile field is
 * (docs/design.md ADM-1, MEM-13).
 *
 * A value object, as {@see PublicId} is for a record that has one: it is made only by {@see of()}, which
 * refuses anything that is not the shape its type's keys have, so that neither a database id, a name nor a
 * path can stand where a key is asked for.
 */
final readonly class RecordKey
{
    /**
     * @param  string  $value  The key, already checked.
     */
    private function __construct(public string $value) {}

    /**
     * The key of a record of a type whose keys have this shape.
     *
     * @param  string  $key  The record's key.
     * @param  string  $pattern  The shape of that type's keys, a regular expression without its delimiters.
     *
     * @throws \InvalidArgumentException When the key is not that shape.
     */
    public static function of(string $key, string $pattern): self
    {
        if (preg_match('/'.$pattern.'/D', $key) !== 1) {
            throw new \InvalidArgumentException('A record key is given a key of the wrong shape.');
        }

        return new self($key);
    }
}
