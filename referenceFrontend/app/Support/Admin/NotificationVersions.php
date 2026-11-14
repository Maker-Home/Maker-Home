<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Channel;
use App\ApiClient\WordingVersion;

/**
 * The words the notifications screens use for a notification's two versions (docs/design.md NTF-1,
 * D201): what each is called, the field of the form and of the API it is sent under, and which channels
 * carry it, said in words. A channel carries one version as a fact of the channel, so a screen says which
 * and never asks.
 */
final class NotificationVersions
{
    /**
     * What a version is called on a page.
     *
     * @param  WordingVersion|string  $version  The version, or a value this frontend does not know.
     */
    public static function name(WordingVersion|string $version): string
    {
        return match ($version) {
            WordingVersion::Long => 'Long version',
            WordingVersion::Short => 'Short version',
            default => $version,
        };
    }

    /**
     * The field a version's wording is sent under, in the form as in the API (`longVersion`).
     *
     * @param  WordingVersion  $version  The version.
     */
    public static function field(WordingVersion $version): string
    {
        return $version->value.'Version';
    }

    /**
     * The sentence that says which channels carry a version: "Sent by email." or "Sent by chat direct
     * message and chat channel."
     *
     * @param  list<Channel|string>  $channels  The channels that carry it, in their order.
     */
    public static function carriedBy(array $channels): string
    {
        $words = array_map(static fn (Channel|string $channel): string => mb_strtolower(IntegrationWords::channel($channel)), $channels);
        $last = array_pop($words);
        if ($last === null) {
            return 'Sent by no channel.';
        }

        return 'Sent by '.($words === [] ? $last : implode(', ', $words).' and '.$last).'.';
    }
}
