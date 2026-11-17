<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseType;
use App\Models\People\Person;
use App\Services\Purchases\Purchases;
use App\Support\Ledger\DueItem;

/**
 * A purchase to open ({@see Purchases::open()}), as the part that sells its type makes it: the type, what it
 * buys from, how many seats, the buyer on record or the name and email typed, the things to bill (whose
 * `forId` is what they are priced for, the event or the plan, until completing the purchase makes the
 * records they bill), whether the card entered is saved, when it stops being payable, the type's own typed
 * details, who starts it and the caller's address.
 */
final readonly class NewPurchase
{
    /** The most seats one purchase holds. */
    public const int MOST_SEATS = 9;

    /**
     * @param  PurchaseType  $type  What it buys.
     * @param  ?PurchaseSubject  $subject  What it buys from; null for a donation's own purchase, which buys from nothing, and only for one.
     * @param  int  $quantity  Seats, or 1.
     * @param  ?Person  $buyer  The buyer on record: the person signed in, or the person a hand-over's token is issued for.
     * @param  ?string  $name  The name a buyer not on record typed.
     * @param  ?string  $email  The email a buyer not on record typed.
     * @param  list<DueItem>  $items  The things to bill, in order; none for what costs nothing.
     * @param  bool  $savesMethod  Whether the card entered is saved for later charges.
     * @param  \DateTimeImmutable  $expiresAt  When it stops being payable.
     * @param  array<string, mixed>  $typed  The type's own typed details, kept unread.
     * @param  ?Person  $startedBy  The person who starts it; null for a caller with no person.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     *
     * @throws \InvalidArgumentException When it names a buyer and typed details of one too, or neither; the
     *                                   quantity is not between 1 and the most seats; or it names a subject
     *                                   for a donation, or none for any other type.
     */
    public function __construct(
        public PurchaseType $type,
        public ?PurchaseSubject $subject,
        public int $quantity,
        public ?Person $buyer,
        public ?string $name,
        public ?string $email,
        public array $items,
        public bool $savesMethod,
        public \DateTimeImmutable $expiresAt,
        public array $typed,
        public ?Person $startedBy,
        public string $callerAddress,
    ) {
        if (($buyer === null) === ($name === null || $email === null) || ($buyer !== null && ($name !== null || $email !== null))) {
            throw new \InvalidArgumentException('A purchase names its buyer on record, or the name and email a buyer not on record typed.');
        }
        if ($quantity < 1 || $quantity > self::MOST_SEATS) {
            throw new \InvalidArgumentException('A purchase holds 1 to '.self::MOST_SEATS.' seats.');
        }
        if (($subject === null) !== ($type === PurchaseType::Donation)) {
            throw new \InvalidArgumentException('A donation\'s own purchase buys from nothing, and every other type names what it buys from.');
        }
        if (trim($callerAddress) === '') {
            throw new \InvalidArgumentException('A purchase is counted by the address it came from.');
        }
    }
}
