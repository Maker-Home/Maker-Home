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
 * The digest is an HMAC-SHA-256 of the number in its one form ({@see digestOf()}), in hexadecimal, under
 * a key of its own ({@see AccessCardDigestKey}), so a copy of the database gives no number, and a short
 * number cannot be found by hashing every number there could be. A scan is matched by it. The digest key outlives a
 * replaced master key, so every digest stays as it was. The encrypted form is the number under the
 * keyring, for its own purpose, exactly as it was typed, since that is what is printed on the card, so
 * that the server can read it back for a door's list; it is never compared. Encrypting it again
 * ({@see reencrypt()}) leaves its digest as it is.
 */
final readonly class AccessCardNumbers implements ReencryptableStore
{
    /** The purpose of the key the numbers are encrypted under. */
    public const string ENCRYPTION_PURPOSE_NAME = 'accessCardNumbers';

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts the numbers.
     * @param  AccessCardDigestKey  $digestKey  The key the digests are made under.
     */
    public function __construct(
        private Keyring $keyring,
        private AccessCardDigestKey $digestKey,
    ) {}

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
     * The digest of any text, so a scanned text of any shape costs the same to look for. This is the one
     * place a number is matched to a card, when it is assigned and at every scan: the text is first
     * brought to its one form, a facility code and card number written as one number
     * ({@see AccessCardNumber::written()}), its leading zeros dropped (one of zeros alone is `0`) and its
     * letters read as capitals, so `0000510001` and `510001` are one card, `ab12` and `AB12` are one card,
     * and `123-45678` and `12345678` are one card. Nothing else of the text is changed, so a text that
     * differs in any other way is another card's or nobody's.
     *
     * @param  string  $text  The text.
     */
    public function digestOf(#[\SensitiveParameter] string $text): string
    {
        $text = AccessCardNumber::written($text);
        $unpadded = ltrim($text, '0');
        $form = strtoupper($unpadded === '' && $text !== '' ? '0' : $unpadded);

        return hash_hmac('sha256', $form, $this->digestKey->key());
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
    public function listUnderOldKeys(): iterable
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
    public function listColumns(): array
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
     * Encrypt one number again, read under its row's lock; its digest stays as it is. The caller is inside
     * a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A number {@see listUnderOldKeys()} named.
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
        $card->encrypted_number = $this->encrypt($this->numberOf($card));
        $card->save();

        return true;
    }
}
