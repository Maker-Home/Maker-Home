<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The one answer to whether an address the browser is to be sent to is a path on the frontend, and not
 * one that leads to another host: it starts with one slash and not two, and holds no backslash, which a
 * browser reads as a slash, and no control character, which could end the header it is written into.
 */
final readonly class LocalPath
{
    /**
     * Whether an address is a path on the frontend.
     *
     * @param  string  $address  The address.
     */
    public static function is(string $address): bool
    {
        return str_starts_with($address, '/') && ! str_starts_with($address, '//') && ! str_contains($address, '\\') && preg_match('/[\x00-\x1f\x7f]/', $address) !== 1;
    }

    /**
     * The address when it is a path on the frontend, and the home page for anything else.
     *
     * @param  string  $address  The address.
     */
    public static function orHome(string $address): string
    {
        return self::is($address) ? $address : '/';
    }
}
