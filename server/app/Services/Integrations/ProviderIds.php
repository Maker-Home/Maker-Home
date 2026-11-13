<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Support\PublicId;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The id a provider is listed under before it has a record (docs/design.md SEC-10, INT-2).
 *
 * A provider is installed by placing its folder, so it is listed, and can be read and changed by its id,
 * before anything has written a record for it. Its id is then made from its name under a key derived
 * from the master key: as long as a random one and as hard to guess by anyone without the key, and the
 * same every time it is asked for. The record made at its first change keeps that id, so a change of the
 * master key later changes no id that is on record.
 */
final readonly class ProviderIds
{
    /** The purpose of the key the ids are made under. */
    public const string PURPOSE_NAME = 'providerIds';

    /**
     * @param  Keyring  $keyring  Gives the key.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The id of the provider of a name, before it has a record.
     *
     * @param  string  $name  The provider's name.
     */
    public function forName(string $name): PublicId
    {
        $key = $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1));

        return PublicId::fromBits(substr(hash_hmac('sha256', $name, $key, true), 0, 16));
    }
}
