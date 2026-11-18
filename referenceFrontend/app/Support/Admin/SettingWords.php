<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A setting's name in words, and the line under it where it has one (docs/design.md OPS-16). The API
 * gives a setting no name of its own, so its name is read from its key: `backupKeepCount` reads "Backup
 * keep count", and `plugins.mail.key` "Plugins mail key". A key whose words would not say what the
 * setting does is named here instead, and a setting that needs a word of when to change it has its line.
 */
final class SettingWords
{
    /** @var array<string, string> The settings named in words of their own, by key. */
    private const array NAMES = [
        'classDemandCountsExpiring' => 'Count expiring certifications as class demand',
    ];

    /** @var array<string, string> The line under a setting's name, by key. */
    private const array HINTS = [
        'classDemandCountsExpiring' => 'Turn this on when more certifications expire.',
    ];

    /**
     * The setting's name in words, its first letter capital.
     *
     * @param  string  $key  The setting's key.
     */
    public static function name(string $key): string
    {
        return self::NAMES[$key] ?? ucfirst(strtolower(implode(' ', array_map(static fn (string $part): string => Words::of($part), explode('.', $key)))));
    }

    /**
     * The line under the setting's name; null where it has none.
     *
     * @param  string  $key  The setting's key.
     */
    public static function hint(string $key): ?string
    {
        return self::HINTS[$key] ?? null;
    }
}
