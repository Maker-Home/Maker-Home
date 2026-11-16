<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

use App\Contracts\People\PersonRecords;
use App\Contracts\Purchases\PurchaseType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Agreements\AgreementVersion;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\People\NewPerson;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseFacts;
use App\Support\Purchases\PurchaseNotGiven;
use App\Support\Refusal;

/**
 * A type of purchase for the ground's tests, whose answers a test sets: what it refuses, the agreements it
 * asks, whether placing throws or cannot give it, and the event it names. It places a purchase by putting
 * a buyer not on record on record from what was typed, and bills each line for the purchase's subject. It
 * counts what it is asked.
 */
final class TestPurchaseType implements PurchaseType
{
    /** The refusal it answers now; null for none. */
    public ?Refusal $refusal = null;

    /** @var list<array{0: AgreementVersion, 1: int, 2: bool}> Each agreement it asks: the version, for whom, and whether required. */
    public array $agreements = [];

    /** Whether placing throws. */
    public bool $throws = false;

    /** Why it cannot be given, where placing answers so; null to place it. */
    public ?string $notGiven = null;

    /** The event's id it names to the guard; null for none. */
    public ?string $eventId = null;

    /** How many times its locks were taken. */
    public int $locks = 0;

    /** How many times it placed a purchase. */
    public int $places = 0;

    /** How many times it was told a purchase was placed. */
    public int $placedTold = 0;

    /**
     * @param  ?PersonRecords  $people  Puts a buyer not on record on record; null for a test that places nothing.
     */
    public function __construct(private readonly ?PersonRecords $people = null) {}

    /**
     * The refusal a test set.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function refusalNow(PurchaseFacts $purchase): ?Refusal
    {
        return $this->refusal;
    }

    /**
     * The agreements a test set.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     * @return list<AskedAgreement>
     */
    #[\Override]
    public function agreementsAsked(PurchaseFacts $purchase): array
    {
        return array_map(static fn (array $asked): AskedAgreement => new AskedAgreement($asked[0], $asked[1], $asked[2]), $this->agreements);
    }

    /**
     * Count the locks taken.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function lockForPlacing(PurchaseFacts $purchase): void
    {
        $this->locks++;
    }

    /**
     * Place it: throw, answer that it cannot be given, or put the buyer on record and bill each line.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function place(PurchaseFacts $purchase): PlacedPurchase|PurchaseNotGiven
    {
        if ($this->throws) {
            throw new \RuntimeException('The test type fails while placing.');
        }
        if ($this->notGiven !== null) {
            return new PurchaseNotGiven(null, $this->notGiven);
        }
        $this->places++;
        if ($this->people === null) {
            throw new \LogicException('The test type places nothing without the people.');
        }
        $buyer = $purchase->buyer ?? $this->people->create(new NewPerson((string) $purchase->details?->name, email: $purchase->details?->email));
        $items = array_map(static fn (PricedLine $line): DueItem => new DueItem($line->item->type, $purchase->purchase->subject_reference, $line->item->words, $line->item->amount), $purchase->lines);

        return new PlacedPurchase($buyer, [0 => $buyer], LedgerInvoiceType::Checkout, $items, AgreementSigningPlace::Registering, []);
    }

    /**
     * Count what it was told.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function placed(PurchaseFacts $purchase): void
    {
        $this->placedTold++;
    }

    /**
     * The event a test set.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function eventIdOf(PurchaseFacts $purchase): ?string
    {
        return $this->eventId;
    }

    /**
     * What the statement says.
     *
     * @param  PurchaseFacts  $purchase  The purchase.
     */
    #[\Override]
    public function description(PurchaseFacts $purchase): string
    {
        return 'A test purchase';
    }
}
