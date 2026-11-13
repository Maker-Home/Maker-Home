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
 * before anything has written a record for it. Its id is made from its name under a key derived from the
 * master key, for two reasons. The id must be the same before and after the first record is made: a
 * client that read the list and then changes the provider's settings names it by the id it was given, and
 * that change is what makes the record, which keeps the id, so a random id drawn at the first change would
 * break every link handed out before it. And the id must not be guessable without the key (SEC-10): a
 * plain hash of the name would let anyone who knows a provider's name, which its folder gives away, reach
 * it by id. So it is as long as a random one and as hard to guess, and the same every time it is asked
 * for. A record keeps the id it was made with, so a change of the master key later changes no id that is
 * on record.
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
