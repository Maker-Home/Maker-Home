<?php

declare(strict_types=1);

namespace Tests\Support\Purchases;

use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\Purchases\ListsRequiredAgreementsOneByOne;
use App\Contracts\Purchases\PurchaseType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\Documents\DocumentVersion;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\People\NewPerson;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseRefused;
use App\Support\Refusal;

/**
 * A type of purchase for the ground's tests, whose answers a test sets: what it refuses, the agreements it
 * asks, whether placing throws or cannot give it, and the session it names. It places a purchase by putting
 * a buyer not on record on record from what was typed, and bills each line for the purchase's subject. It
 * counts what it is asked. Placing it can take two locks in turn on its first try, so a test makes it a
 * deadlock's victim.
 */
final class TestPurchaseType implements PurchaseType
{
    use ListsRequiredAgreementsOneByOne;

    /** The refusal it answers now; null for none. */
    public ?Refusal $refusal = null;

    /** @var list<array{0: DocumentVersion, 1: int, 2: bool}> Each agreement it asks: the version, for whom, and whether required. */
    public array $agreements = [];

    /** Whether placing always throws. */
    public bool $throws = false;

    /** How many times in a row placing throws before it places. */
    public int $throwsTimes = 0;

    /** What placing throws; a plain failure where null. */
    public ?\Throwable $failure = null;

    /** Whether placing puts a second person on record as attendee 1, for whom the buyer signs. */
    public bool $withSecondPerson = false;

    /** @var ?array{0: string, 1: string} Two locks the first placing takes, one after the other, for a test that makes it a deadlock's victim; null for none. */
    public ?array $locksInTurn = null;

    /** How many times in a row being told a purchase was placed throws before it is told. */
    public int $placedThrowsTimes = 0;

    /** How many times placing was tried. */
    public int $tries = 0;

    /** Why it cannot be given, where placing answers so; null to place it. */
    public ?string $notGiven = null;

    /** The session's id it names to the guard; null for none. */
    public ?string $sessionId = null;

    /** How many times its locks were taken. */
    public int $locks = 0;

    /** How many times it placed a purchase. */
    public int $places = 0;

    /** How many times it was told a purchase was placed. */
    public int $placedTold = 0;

    /**
     * @param  ?PersonRepository  $people  Puts a buyer not on record on record; null for a test that places nothing.
     * @param  ?NamedLock  $namedLocks  Takes the locks of a test that makes placing a deadlock's victim; null for none.
     */
    public function __construct(private readonly ?PersonRepository $people = null, private readonly ?NamedLock $namedLocks = null) {}

    /**
     * The refusal a test set.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function checkAvailable(PurchaseContext $purchase): ?Refusal
    {
        return $this->refusal;
    }

    /**
     * The agreements a test set.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return list<AskedAgreement>
     */
    #[\Override]
    public function listRequiredAgreements(PurchaseContext $purchase): array
    {
        return array_map(static fn (array $asked): AskedAgreement => new AskedAgreement($asked[0], $asked[1], $asked[2]), $this->agreements);
    }

    /**
     * None: the test type gives no sign-in.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function grantsSignIn(PurchaseContext $purchase): bool
    {
        return false;
    }

    /**
     * Count the locks taken.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function lockForPlacing(PurchaseContext $purchase): void
    {
        $this->locks++;
    }

    /**
     * Place it: take the two locks in turn on the first try, throw, answer that it cannot be given, or put
     * the buyer on record, and a second person where a test asks, and bill each line.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \RuntimeException When a lock is not given in its wait.
     */
    #[\Override]
    public function place(PurchaseContext $purchase): PlacedPurchase|PurchaseRefused
    {
        $this->tries++;
        if ($this->locksInTurn !== null && $this->namedLocks !== null) {
            [$first, $second] = $this->locksInTurn;
            $this->locksInTurn = null;
            if (! $this->namedLocks->acquireForTransaction($first, 30.0) || ! $this->namedLocks->acquireForTransaction($second, 30.0)) {
                throw new \RuntimeException('A lock of the test type was not given in its wait.');
            }
        }
        if ($this->throws || $this->throwsTimes > 0) {
            $this->throwsTimes = max(0, $this->throwsTimes - 1);

            throw $this->failure ?? new \RuntimeException('The test type fails while placing.');
        }
        if ($this->notGiven !== null) {
            return new PurchaseRefused(null, $this->notGiven);
        }
        $this->places++;
        if ($this->people === null) {
            throw new \LogicException('The test type places nothing without the people.');
        }
        $buyer = $purchase->buyer ?? $this->people->create(new NewPerson((string) $purchase->details?->name, email: $purchase->details?->email));
        $people = [0 => $buyer];
        if ($this->withSecondPerson) {
            $people[1] = $this->people->create(new NewPerson('Sample Second Person'));
        }
        $subject = $purchase->purchase->subject_reference ?? throw new \LogicException('The test type sells seats, whose purchase names its subject.');
        $items = array_map(static fn (PricedLine $line): DueItem => new DueItem($line->item->type, $subject, $line->item->words, $line->item->amount), $purchase->lines);

        return new PlacedPurchase($buyer, $people, LedgerInvoiceType::Checkout, $items, AgreementSigningPlace::Registering, []);
    }

    /**
     * Count what it was told, or throw as many times as a test asks first.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     *
     * @throws \RuntimeException While a test asks it to.
     */
    #[\Override]
    public function afterPlaced(PurchaseContext $purchase): void
    {
        if ($this->placedThrowsTimes > 0) {
            $this->placedThrowsTimes--;

            throw new \RuntimeException('The test type fails while it is told.');
        }
        $this->placedTold++;
    }

    /**
     * The session a test set.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function getSessionId(PurchaseContext $purchase): ?string
    {
        return $this->sessionId;
    }

    /**
     * What the statement says.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    #[\Override]
    public function description(PurchaseContext $purchase): string
    {
        return 'A test purchase';
    }
}
