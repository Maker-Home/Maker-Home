<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\NamedLock;
use App\Contracts\People\AddressOnFile;
use App\Contracts\Purchases\PurchaseType;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Purchases\Purchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseTypes;

/**
 * The one rule of a visitor's purchase that gives the address typed a sign-in, whatever its type
 * (docs/design.md MEM-4, SVC-8, SEC-16): a joining, or an item at a recurring price. Each such type takes
 * {@see lock()} first in its own lock order and asks {@see RefusalCode()} before a charge is ordered, so of
 * two such purchases of one address, of one type or of two, only one is ever charged at a time: the other
 * is refused while that one's charge is out, and once it has given the address a sign-in the address is on
 * file and the other is refused for that. Which purchases give a sign-in is each type's own answer
 * ({@see PurchaseType::grantsSignIn()}), so this names no type.
 */
final readonly class SignInGrantingPurchases
{
    /** How long the lock of one address is waited for, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  Purchases  $purchases  Whether another purchase's charge is under way.
     * @param  PurchaseTypes  $types  Whether another purchase gives a sign-in.
     * @param  AddressOnFile  $onFile  Whether the address is on file.
     * @param  NamedLock  $locks  One such purchase of an address paid at a time.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseTypes $types,
        private AddressOnFile $onFile,
        private NamedLock $locks,
    ) {}

    /**
     * Take the lock of the purchase's address, for the open transaction; nothing for one that holds no
     * address.
     *
     * @param  PurchaseContext  $purchase  A purchase that gives a sign-in.
     *
     * @throws \RuntimeException When another purchase holds the lock for longer than the wait.
     */
    public function lock(PurchaseContext $purchase): void
    {
        $digest = $purchase->purchase->email_digest;
        if ($digest === null) {
            return;
        }
        if (! $this->locks->acquireForTransaction('purchase.signInAddress.'.$digest, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another purchase of the same address took too long.');
        }
    }

    /**
     * Why the purchase may not be charged now, as a code its type puts in its own words: `accountExists`
     * where its address is on file, `paymentUnderWay` while another open visitor's purchase of the same
     * address that gives a sign-in, of any type, has a charge not yet settled; null where it may.
     *
     * @param  PurchaseContext  $purchase  A purchase that gives a sign-in, its lock taken.
     */
    public function refusalCode(PurchaseContext $purchase): ?RefusalCode
    {
        $email = $purchase->details?->email;
        if ($email !== null && $this->onFile->listByEmail($email) !== []) {
            return RefusalCode::AccountExists;
        }

        return $this->anotherUnderWay($purchase->purchase) ? RefusalCode::PaymentUnderWay : null;
    }

    /**
     * Whether another open visitor's purchase of the same address that gives a sign-in has a charge not yet
     * settled.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private function anotherUnderWay(Purchase $purchase): bool
    {
        if ($purchase->email_digest === null) {
            return false;
        }
        $others = Purchase::query()->whereKeyNot($purchase->id)->whereNull('buyer_person_id')->where('email_digest', $purchase->email_digest)
            ->whereNull('completed_at')->whereNull('canceled_at')->whereNull('unfulfilled_reason')->orderBy('id')->get();
        foreach ($others as $other) {
            if ($this->purchases->chargeUnderWay($other) && $this->types->of($other->type)->grantsSignIn($this->purchases->getDetails($other))) {
                return true;
            }
        }

        return false;
    }
}
