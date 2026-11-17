<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\AccessCards\AccessCard;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;

/**
 * The two forms an access card's number is kept in (docs/design.md ACC-6, SEC-4, SEC-64, AUD-9), and the
 * store of the encrypted one, which is re-encryptable.
 *
 * The digest is an HMAC-SHA-256 of the number, in hexadecimal, under a key derived from the master key
 * for this purpose alone, so a copy of the database gives no number, and a short number cannot be found
 * by hashing every number there could be. A scan is matched by it. The encrypted form is the number under
 * the keyring, for its own purpose, so that the server can read it back for a door's list. A replaced
 * master key changes the digest key as well: encrypting a card's number again ({@see reencrypt()}) writes
 * its digest again under the current key in the same step, and a card whose row is not yet done is not
 * matched until it is.
 */
final readonly class AccessCardNumbers implements ReencryptableStore
{
    /** The purpose of the key the digests are made under. */
    public const string DIGEST_PURPOSE_NAME = 'accessCardNumberDigests';

    /** The purpose of the key the numbers are encrypted under. */
    public const string ENCRYPTION_PURPOSE_NAME = 'accessCardNumbers';

    /**
     * @param  Keyring  $keyring  Gives the digest key, and encrypts and decrypts the numbers.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The purpose the numbers are encrypted for.
     */
    public static function encryptionPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::ENCRYPTION_PURPOSE_NAME, 1);
    }

    /**
     * The digest of a number, as a card's row keeps it.
     *
     * @param  AccessCardNumber  $number  The number.
     */
    public function digest(AccessCardNumber $number): string
    {
        return $this->digestOf($number->text());
    }

    /**
     * The digest of any text, so a scanned text of any shape costs the same to look for.
     *
     * @param  string  $text  The text.
     */
    public function digestOf(#[\SensitiveParameter] string $text): string
    {
        return hash_hmac('sha256', $text, $this->keyring->derivedKey(new KeyPurpose(self::DIGEST_PURPOSE_NAME, 1)));
    }

    /**
     * A number encrypted, as a card's row keeps it.
     *
     * @param  AccessCardNumber  $number  The number.
     */
    public function encrypt(AccessCardNumber $number): string
    {
        return $this->keyring->encrypt(self::encryptionPurpose(), $number->text());
    }

    /**
     * A card's number, read back from its row.
     *
     * @param  AccessCard  $card  The card.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     * @throws \LogicException When what decrypts is not the shape of a number, which cannot be.
     */
    public function numberOf(AccessCard $card): AccessCardNumber
    {
        return AccessCardNumber::parse($this->keyring->decrypt(self::encryptionPurpose(), $card->encrypted_number))
            ?? throw new \LogicException('A card\'s stored number is not the shape of a number.');
    }

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Access card numbers';
    }

    /**
     * The numbers under old keys, read a chunk at a time.
     *
     * @return iterable<StoredSecret>
     */
    #[\Override]
    public function underOldKeys(): iterable
    {
        foreach (AccessCard::query()->orderBy('id')->lazyById() as $card) {
            if ($this->keyring->needsReencryption(self::encryptionPurpose(), $card->encrypted_number)) {
                yield new StoredSecret($card->public_id, StoredSecret::keysOf($card->encrypted_number));
            }
        }
    }

    /**
     * The cards' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return ['access_cards.encrypted_number'];
    }

    /**
     * It can.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Encrypt one number again and write its digest again, read under its row's lock. The caller is inside
     * a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A number {@see underOldKeys()} named.
     * @return bool False when it is under the current keys already.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $card = AccessCard::query()->where('public_id', $secret->id)->lockForUpdate()->first();
        if ($card === null || ! $this->keyring->needsReencryption(self::encryptionPurpose(), $card->encrypted_number)) {
            return false;
        }
        $number = $this->numberOf($card);
        $card->encrypted_number = $this->encrypt($number);
        $card->number_digest = $this->digest($number);
        $card->save();

        return true;
    }
}
