<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * What the core asks a payment plugin to complete a checkout with (docs/design.md section 8.2): the
 * checkout as it was begun, the payment company's own id for it as the beginning answered it, which the core
 * kept from the start, and what the payer's entry gave, passed on unread. For fields, that is the object
 * the plugin's own script handed back; for a redirect, the query the payer came back with. A plugin
 * completes only the checkout it began under that id, for what it was begun with, so an entry the payer
 * brings back from another checkout completes nothing here. The core holds no card, so an entry that
 * holds what could be a card's number is refused before any plugin is asked (PAY-1).
 *
 * Whether a payer's entry may be taken at all is decided once, by {@see refusalOfEntry()}: the operation
 * that orders a completion asks it before it records anything, and the guarded wrapper asks it again
 * before the plugin is asked, so an entry with a card's number in it is never at rest here. The entry
 * carries the payment company's single-use token for the payer's card, so no dump, log or JSON of a
 * completion shows it.
 */
final readonly class PaymentCheckoutCompletion implements \JsonSerializable
{
    /** The most entries the payer's entry holds, at any depth. */
    public const int MAX_ENTRIES = 50;

    /**
     * @param  string  $referenceId  The system's own id for the checkout's charge, as the checkout was begun with.
     * @param  string  $idempotencyKey  The key the call is made under, made from the row it serves.
     * @param  Money  $amount  What to charge, as the checkout was begun with.
     * @param  bool  $saveMethod  Whether to save the method, as the checkout was begun with.
     * @param  string  $description  What the charge is for.
     * @param  array<string, mixed>  $entry  What the payer's entry gave: text, whole numbers, yes or no,
     *                                       nothing, and lists and maps of them.
     * @param  ?string  $providerReference  The payment company's own id for the checkout, as its beginning answered it; null where it gave none.
     *
     * @throws \InvalidArgumentException When a value is not of its shape, or the entry holds too much or
     *                                   something other than those: {@see refusalOfEntry()} is asked first.
     */
    public function __construct(
        public string $referenceId,
        public string $idempotencyKey,
        public Money $amount,
        public bool $saveMethod,
        public string $description,
        #[\SensitiveParameter] public array $entry,
        public ?string $providerReference = null,
    ) {
        if (! PaymentFields::isReference($referenceId) || ! PaymentFields::isReference($idempotencyKey)) {
            throw new \InvalidArgumentException('A completion names its reference and its key in letters, digits and . _ : -.');
        }
        if (! PaymentFields::isAmount($amount) || ($amount->amount === 0 && ! $saveMethod) || ! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A completion charges an amount above nothing or saves a method, and says what it is for.');
        }
        $unreadable = self::unreadable($entry);
        if ($unreadable !== null) {
            throw new \InvalidArgumentException($unreadable->devMessage);
        }
        if ($providerReference !== null && ! PaymentFields::isProviderReference($providerReference)) {
            throw new \InvalidArgumentException('A completion names the payment company\'s own id for its checkout in printable characters.');
        }
    }

    /**
     * The completion with the payer's entry hidden, for a dump or a log.
     *
     * @return array<string, string|int|bool|null>
     */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * The completion with the payer's entry hidden, as JSON and as the logger writes it.
     *
     * @return array<string, string|int|bool|null>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return [
            'referenceId' => $this->referenceId,
            'idempotencyKey' => $this->idempotencyKey,
            'amount' => $this->amount->amount,
            'currency' => $this->amount->currency,
            'saveMethod' => $this->saveMethod,
            'description' => $this->description,
            'entry' => '(hidden)',
            'providerReference' => $this->providerReference,
        ];
    }

    /**
     * The one decider of a payer's entry: the refusal of one that holds more than
     * {@see MAX_ENTRIES} values, something that is not text, a whole number, yes or no, nothing or a list
     * or map of them (a number with a fraction included), or what could be a card's number, read as a
     * payer's entry is read ({@see PaymentCardDigits::payerEntry()}); none for an entry that may be taken.
     * A refusal never repeats the entry.
     *
     * @param  array<array-key, mixed>  $entry  What the payer's entry gave, as it came.
     */
    public static function refusalOfEntry(array $entry): ?Refusal
    {
        $unreadable = self::unreadable($entry);
        if ($unreadable !== null) {
            return $unreadable;
        }
        if (PaymentCardDigits::payerEntry()->anyHolds($entry)) {
            return new Refusal(RefusalCode::InvalidArgument, 'Card details are typed only into the payment company\'s own fields, never sent here.', 'The payer\'s entry holds what could be a card\'s number, which this system never takes (PAY-1).');
        }

        return null;
    }

    /**
     * The refusal of an entry that holds too much, or something that cannot be read as an entry's
     * values; none for one of its shape, whatever it holds.
     *
     * @param  array<array-key, mixed>  $entry  What the payer's entry gave, as it came.
     */
    private static function unreadable(array $entry): ?Refusal
    {
        if (count($entry, COUNT_RECURSIVE) > self::MAX_ENTRIES) {
            return new Refusal(RefusalCode::InvalidArgument, 'The payment details sent are more than a checkout takes.', 'A payer\'s entry holds at most '.self::MAX_ENTRIES.' values.');
        }
        if (! PaymentCardDigits::isPlain($entry)) {
            return new Refusal(RefusalCode::InvalidArgument, 'The payment details sent could not be read.', 'A payer\'s entry holds text, whole numbers, yes or no, nothing, and lists and maps of them, and nothing else.');
        }

        return null;
    }
}
