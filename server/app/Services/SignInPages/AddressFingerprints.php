<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The one form an email address is counted and named by where it must not be read (docs/design.md
 * SEC-14, SEC-20, SEC-28, LOG-3): the address trimmed and in lower case, then hashed under a key derived
 * from the master key for this purpose alone.
 *
 * Every count kept for an address (wrong passwords, links emailed to it), every security event whose
 * subject is an address, every browser's note of an address it signed in with and every log line that
 * says which address is about one address by this fingerprint, so one address is one subject wherever
 * it is counted, and nobody who holds a list of addresses can tell which of them a fingerprint is
 * without the key. Two spellings that lower-case apart (an İ typed for an i) are two fingerprints, and
 * {@see SignInAccounts::byAddress()} finds nobody for the one that is not the address on file, so each
 * spelling's fresh counts reach nobody. A change of the master key gives every address a new
 * fingerprint, which starts the counts afresh and leaves every browser a stranger to its addresses.
 */
final readonly class AddressFingerprints
{
    /** The purpose of the key the fingerprints are made under. */
    public const string PURPOSE_NAME = 'signInAddressFingerprints';

    /**
     * @param  Keyring  $keyring  Gives the key.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The fingerprint of an address, in hexadecimal.
     *
     * @param  string  $address  The address, as typed or stored.
     */
    public function of(string $address): string
    {
        return hash_hmac('sha256', self::normal($address), $this->keyring->derivedKey(new KeyPurpose(self::PURPOSE_NAME, 1)));
    }

    /**
     * An address as it is compared and counted: trimmed, in lower case.
     *
     * @param  string  $address  The address.
     */
    public static function normal(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}
