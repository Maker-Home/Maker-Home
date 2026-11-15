<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The one form a phone number and a code that confirms it are kept and counted by (docs/design.md SEC-14,
 * LOG-3): each hashed under a key derived from the master key for this purpose alone, so nobody who reads
 * the working table, or a list of numbers, can tell which number or which code a row holds without the
 * key. A code's fingerprint is bound to the code's own id, so the same digits sent twice are two
 * fingerprints. A change of the master key gives every number and code a new fingerprint, which ends
 * every code standing then and starts the counts afresh.
 */
final readonly class PhoneCodeFingerprints
{
    /** The purpose of the key the fingerprints are made under. */
    public const string PURPOSE_NAME = 'phoneConfirmationCodes';

    /**
     * @param  Keyring  $keyring  Gives the key.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The fingerprint of a number, in hexadecimal.
     *
     * @param  string  $number  The number, in full form.
     */
    public function ofNumber(string $number): string
    {
        return $this->hash('number:'.$number);
    }

    /**
     * The fingerprint of a code, in hexadecimal.
     *
     * @param  string  $codeId  The public id of the code's row.
     * @param  string  $code  The code's digits.
     */
    public function ofCode(string $codeId, #[\SensitiveParameter] string $code): string
    {
        return $this->hash('code:'.$codeId.':'.$code);
    }

    /**
     * The keyed hash of a value.
     *
     * @param  string  $value  The value.
     */
    private function hash(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $value, $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1)));
    }
}
