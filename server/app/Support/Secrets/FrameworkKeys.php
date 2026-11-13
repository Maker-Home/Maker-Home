<?php

declare(strict_types=1);

namespace App\Support\Secrets;

/**
 * Laravel's own encryption key, derived from the master key, so that one secret starts the server
 * (docs/design.md SEC-4, SEC-64).
 *
 * `config/app.php` sets `app.key` from {@see current()} and `app.previous_keys` from {@see previous()}.
 * The key is the keyring's derived key for the purpose `framework`; the previous keys are the same
 * purpose under every retired master key and every older purpose version, so a cookie or a session made
 * before a replacement still reads. Laravel's encrypter writes no key version, so it protects only
 * cookies and session payloads; stored data uses the keyring. `key:generate` is never used.
 */
final class FrameworkKeys
{
    /** The purpose's name. */
    public const string PURPOSE_NAME = 'framework';

    /** The purpose's current version. */
    public const int PURPOSE_VERSION = 1;

    /**
     * The purpose Laravel's key is derived for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, self::PURPOSE_VERSION);
    }

    /**
     * `app.key` in Laravel's form.
     *
     * @param  ?string  $masterKeyText  `MH_ENCRYPTION_KEY`; null when it is not set.
     * @return ?string `base64:` and the 32 bytes; null without a master key, which Laravel's encrypter
     *                 refuses at its first use.
     *
     * @throws \InvalidArgumentException When the master key is not in its form.
     */
    public static function current(#[\SensitiveParameter] ?string $masterKeyText): ?string
    {
        if ($masterKeyText === null || trim($masterKeyText) === '') {
            return null;
        }
        $purpose = self::purpose();

        return self::laravelForm(MasterKey::fromText($masterKeyText)->derive($purpose->context($purpose->version)));
    }

    /**
     * `app.previous_keys` in Laravel's form.
     *
     * @param  ?string  $masterKeyText  `MH_ENCRYPTION_KEY`; null when it is not set.
     * @param  ?string  $retiredKeysText  `MH_ENCRYPTION_KEY_PREVIOUS`; null when it is not set.
     * @return list<string>
     *
     * @throws \InvalidArgumentException When a key is not in its form.
     */
    public static function previous(#[\SensitiveParameter] ?string $masterKeyText, #[\SensitiveParameter] ?string $retiredKeysText): array
    {
        if ($masterKeyText === null || trim($masterKeyText) === '') {
            return [];
        }
        $purpose = self::purpose();
        $keys = [];
        for ($version = 1; $version < $purpose->version; $version++) {
            $keys[] = self::laravelForm(MasterKey::fromText($masterKeyText)->derive($purpose->context($version)));
        }
        foreach (MasterKey::listFromText($retiredKeysText) as $retired) {
            for ($version = 1; $version <= $purpose->version; $version++) {
                $keys[] = self::laravelForm($retired->derive($purpose->context($version)));
            }
        }

        return $keys;
    }

    /**
     * Raw key bytes as Laravel's configuration writes a key.
     *
     * @param  string  $bytes  The 32 bytes.
     */
    private static function laravelForm(string $bytes): string
    {
        return 'base64:'.base64_encode($bytes);
    }
}
