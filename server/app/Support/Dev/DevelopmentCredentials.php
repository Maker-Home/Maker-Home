<?php

declare(strict_types=1);

namespace App\Support\Dev;

use App\Support\Database\RuntimeEnvironment;

/**
 * The development frontend's key and client secret, which the repository holds (docs/design.md SEC-4,
 * API-17): refused at use outside development, by their fingerprints, as the development master key is
 * refused at boot. A database that had the samples loaded on a developer's machine and is later served as
 * production keeps their rows, and so a key that passes on sign-ins and a client secret whose texts
 * everyone can read; outside development neither is accepted, whatever the rows say.
 *
 * The fingerprints are of the values the sample data makes and `compose.override.yml` gives the
 * frontend's container, and a test holds the two to each other.
 */
final readonly class DevelopmentCredentials
{
    /** The SHA-256 of each development frontend's key the sample data has made, the one from before keys carried the mark among them. */
    public const array KEY_FINGERPRINTS = [
        '58010af378afed90556474cab2be676cc21216bfba2edb1880213ffd7bbb74af',
        '76cdf6214600f061fca7b586aa5250fd140f1132b287e761f95df9800b9f01d6',
    ];

    /** The SHA-256 of the development frontend's client secret. */
    public const string CLIENT_SECRET_FINGERPRINT = 'f0401701f3450a0fcc0e595cd8b9205665d84c03f4746d64e331a6e2e7c0232a';

    /**
     * @param  RuntimeEnvironment  $environment  Where this runs.
     */
    public function __construct(private RuntimeEnvironment $environment) {}

    /**
     * Whether a presented key is refused here: one of the development keys, outside development.
     *
     * @param  string  $presented  The key's text as sent.
     */
    public function refusesKey(#[\SensitiveParameter] string $presented): bool
    {
        return $this->environment->isProduction() && in_array(hash('sha256', $presented), self::KEY_FINGERPRINTS, true);
    }

    /**
     * Whether a presented client secret is refused here: the development client's, outside development.
     *
     * @param  string  $presented  The secret as sent.
     */
    public function refusesClientSecret(#[\SensitiveParameter] string $presented): bool
    {
        return $this->environment->isProduction() && hash_equals(self::CLIENT_SECRET_FINGERPRINT, hash('sha256', $presented));
    }
}
