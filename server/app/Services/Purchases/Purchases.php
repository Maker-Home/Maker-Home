<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\NamedLock;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Purchases\PurchaseType;
use App\Models\Checkouts\Checkout;
use App\Models\Documents\Document;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseLine;
use App\Models\Purchases\PurchaseMade;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountCodeRule;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuoteFacts;
use App\Support\PublicId;
use App\Support\Purchases\KeptSignature;
use App\Support\Purchases\NewPurchase;
use App\Support\Purchases\PaidPurchase;
use App\Support\Purchases\PurchaseAgreementState;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseDetails;
use App\Support\Purchases\PurchaseMadeItem;
use App\Support\Purchases\PurchasesSettings;
use App\Support\Purchases\PurchaseSubject;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Purchases\PurchaseView;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Log\LoggerInterface;

/**
 * Purchases (PAY-2, SEC-13, AGR-2): what a person buys before any invoice exists.
 *
 * The part that sells a type opens one; the ground keeps its secret, its price, the signatures given
 * before its person is on record, its time limit and the bounds on how many stand open; and where it
 * stands is worked out each time, never stored. A purchase is reached by its secret alone: its id is no
 * credential, and it carries no field of a person. What was typed is working state
 * ({@see PurchaseDetailsStore}). Paying it is the checkouts part's, and placing it, when its charge
 * succeeds or when it has nothing to pay, is {@see PurchasePlacing}'s.
 */
final readonly class Purchases
{
    /** How many random bytes a purchase's secret has: 256 bits. */
    public const int SECRET_BYTES = 32;

    /** The name of the keys the email and the address are digested under. */
    public const string DIGEST_PURPOSE_NAME = 'purchaseDigests';

    /** How long a write waits for the lock of an email's or an address's open purchases, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** How a moment is handed to a query. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The most agreements one purchase asks. */
    public const int MOST_AGREEMENTS = 25;

    /**
     * @param  ConnectionResolverInterface  $connections  Whether the caller's transaction is open. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The locks of the bounds on open purchases.
     * @param  PriceQuotes  $prices  Prices what a purchase bills.
     * @param  LedgerReader  $ledger  The organization's currency, and what a purchase's invoice owes.
     * @param  PurchaseDetailsStore  $details  What was typed.
     * @param  PurchaseTypes  $types  Each type's part.
     * @param  AgreementDocuments  $repository  The agreements and their versions.
     * @param  AgreementRepository  $agreements  Whether a buyer on record is current.
     * @param  Keyring  $keyring  The key the digests are made with.
     * @param  RandomSource  $random  The secret.
     * @param  SettingsReader  $settings  The bounds.
     * @param  MembershipDays  $days  The time now and today.
     * @param  LoggerInterface  $log  The log.
     * @param  DiscountRedemptions  $redemptions  Whether the discount code kept with a purchase still holds.
     * @param  PurchaseRefunds  $refunds  Where the money of one unfulfilled is.
     * @param  PurchaseCreditColumn  $creditColumn  Whether a purchase keeps what of its buyer's credit it holds yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private PriceQuotes $prices,
        private LedgerReader $ledger,
        private PurchaseDetailsStore $details,
        private PurchaseTypes $types,
        private AgreementDocuments $repository,
        private AgreementRepository $agreements,
        private Keyring $keyring,
        private RandomSource $random,
        private SettingsReader $settings,
        private MembershipDays $days,
        private LoggerInterface $log,
        private DiscountRedemptions $redemptions,
        private PurchaseRefunds $refunds,
        private PurchaseCreditColumn $creditColumn,
    ) {}

    /**
     * The fingerprint a purchase's secret is kept as.
     *
     * @param  string  $secret  The secret.
     */
    public static function fingerprint(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', 'purchaseSecret:'.$secret);
    }

    /**
     * A purchase by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?Purchase
    {
        return PublicId::isWellFormed($publicId) ? Purchase::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * A purchase by its row key; null for none.
     *
     * @param  ?int  $key  Its row key.
     */
    public function byKey(?int $key): ?Purchase
    {
        return $key === null ? null : Purchase::query()->whereKey($key)->first();
    }

    /**
     * Whether a secret is a purchase's own: its id alone is no credential.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $secret  The secret sent.
     */
    public function holdsSecret(Purchase $purchase, #[\SensitiveParameter] string $secret): bool
    {
        return hash_equals($purchase->secret_fingerprint, self::fingerprint($secret));
    }

    /**
     * Open a purchase, inside the caller's transaction: price what it bills, hold it to the bounds on open
     * purchases for its email and its address, and keep what was typed. It cancels nothing: an earlier
     * purchase is replaced only by the one who holds its secret, or by its buyer signed in, through the
     * type's part ({@see replace()}, {@see openOfBuyer()}), so a stranger who types an address stops no
     * purchase of its owner. Only purchases that have begun a checkout count against the bound of an email,
     * so holds a stranger made under it never refuse its owner. It makes no person, no invoice and no record
     * of its type.
     *
     * @param  NewPurchase  $new  What to open.
     * @return StartedPurchase|Refusal A refusal with code `overLimit` past either bound; `priceUnavailable`,
     *                                 `codeRefused` or `currencyRefused` as the price quote answers.
     *
     * @throws \LogicException Outside a transaction, or for a type no part answers.
     */
    public function open(NewPurchase $new): StartedPurchase|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A purchase is opened inside the transaction of the operation that makes it.');
        }
        if (! $this->types->has($new->type)) {
            throw new \LogicException("No part answers the purchase type {$new->type->value}.");
        }
        $currency = $this->ledger->currency();
        $lines = [];
        if ($new->items !== []) {
            $priced = $this->prices->quote(new PriceRequest($new->items, $this->days->today(), $new->buyer?->public_id));
            if ($priced instanceof Refusal) {
                return $priced;
            }
            $lines = $priced;
        }
        foreach ($lines as $line) {
            if ($line->item->amount->currency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This is not priced in the currency the organization charges in, so it is not sold here.', 'A thing to bill is in another currency than the organization charges in (PAY-5).');
            }
        }
        $emailDigest = $new->email === null ? null : $this->emailDigest($new->email);
        $addressDigest = $this->addressDigest($new->callerAddress);
        foreach (array_filter(['purchases.email.'.$emailDigest => $emailDigest !== null, 'purchases.address.'.$addressDigest => true]) as $lock => $take) {
            if (! $this->locks->acquireForTransaction($lock, self::LOCK_WAIT_SECONDS)) {
                throw new \RuntimeException('Another purchase of the same buyer took too long.');
            }
        }
        $now = $this->days->now();
        if ($emailDigest !== null && self::openAt($now)->where('email_digest', $emailDigest)->whereExists(static function (QueryBuilder $checkout): void {
            $checkout->from('checkouts')->whereColumn('checkouts.purchase_id', 'purchases.id');
        })->count() >= $this->settings->integer(PurchasesSettings::OPEN_PER_EMAIL)) {
            return $this->overLimit('email');
        }
        if (self::openAt($now)->where('address_digest', $addressDigest)->count() >= $this->settings->integer(PurchasesSettings::OPEN_PER_ADDRESS)) {
            return $this->overLimit('address');
        }
        $secret = rtrim(strtr(base64_encode($this->random->bytes(self::SECRET_BYTES)), '+/', '-_'), '=');
        $purchase = new Purchase([
            'type' => $new->type,
            'secret_fingerprint' => self::fingerprint($secret),
            'buyer_person_id' => $new->buyer?->id,
            'started_by_person_id' => $new->startedBy?->id,
            'subject_type' => $new->subject->type,
            'subject_reference' => $new->subject->id,
            'subject_name' => $new->subject->name,
            'quantity' => $new->quantity,
            'email_digest' => $emailDigest,
            'address_digest' => $addressDigest,
            'discount_code_id' => null,
            'saves_method' => $new->savesMethod,
            'currency' => $currency,
            'total_amount' => array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines)),
            // Written only once its column is there: it holds nothing until its first checkout.
            ...($this->creditColumn->isThere() ? ['credit_applied' => 0] : []),
            'expires_at' => $new->expiresAt,
            'completed_at' => null,
            'canceled_at' => null,
            'unfulfilled_reason' => null,
            'invoice_id' => null,
        ]);
        $purchase->save();
        $people = self::personKeysOf($lines);
        foreach ($lines as $position => $line) {
            self::lineOf($purchase, $position, $line, $people)->save();
        }
        $this->details->keep($purchase, new PurchaseDetails($new->name, $new->email, $new->typed), $now);
        $this->log->info('Purchase opened', ['purchaseId' => $purchase->public_id, 'type' => $purchase->type->value, 'total' => $purchase->total_amount]);

        return new StartedPurchase($this->view($purchase), $secret);
    }

    /**
     * Where a purchase stands, worked out now, by the first that fits: unfulfilled, completed, canceled,
     * open while its time is ahead or a charge for it is not settled, and expired for good otherwise.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function stateOf(Purchase $purchase): PurchaseState
    {
        return $this->stateWith($purchase, fn (): bool => $this->chargeUnderWay($purchase));
    }

    /**
     * Whether a charge for a purchase is ordered and unsettled.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function chargeUnderWay(Purchase $purchase): bool
    {
        return isset($this->chargesUnderWay([$purchase])[$purchase->id]);
    }

    /**
     * Which of some purchases have a charge ordered and unsettled, as {@see chargeUnderWay()} answers it for one,
     * in one statement for them all.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return array<int, true> By the row keys of those that have; the others are left out.
     */
    private function chargesUnderWay(array $purchases): array
    {
        $underWay = [];
        foreach (Checkout::query()->whereIn('purchase_id', array_map(static fn (Purchase $purchase): int => $purchase->id, $purchases))->whereNotNull('completed_at')
            ->whereIn('charge_reference', Charge::query()->whereIn('state', self::unsettled())->select('public_id'))->distinct()->pluck('purchase_id') as $key) {
            $underWay[(int) $key] = true;
        }

        return $underWay;
    }

    /**
     * Where a purchase stands, as {@see stateOf()} works it out, asking whether a charge for it is under way only
     * where its time is behind it.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  \Closure(): bool  $underWay  Whether a charge for it is ordered and unsettled.
     */
    private function stateWith(Purchase $purchase, \Closure $underWay): PurchaseState
    {
        return match (true) {
            $purchase->unfulfilled_reason !== null => PurchaseState::Unfulfilled,
            $purchase->completed_at !== null => PurchaseState::Completed,
            $purchase->canceled_at !== null => PurchaseState::Canceled,
            $purchase->expires_at > $this->days->now(), $underWay() => PurchaseState::Open,
            default => PurchaseState::Expired,
        };
    }

    /**
     * The purchase a payment paid for, with where it stands now: the one whose checkout's charge the
     * payment records; null for a payment of no purchase.
     *
     * @param  Payment  $payment  The payment.
     */
    public function paidBy(Payment $payment): ?PaidPurchase
    {
        return $this->paidByEach([$payment])[$payment->id] ?? null;
    }

    /**
     * The purchase each of some payments paid for, with where it stands now, as {@see paidBy()} says it for
     * one: the purchases are read for them all in two statements, and where each stands is worked out for each.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return array<int, PaidPurchase> By the payment's row key; a payment of no purchase is left out.
     */
    public function paidByEach(array $payments): array
    {
        $references = array_values(array_unique(array_map(static fn (Payment $payment): string => $payment->reference, array_filter($payments, static fn (Payment $payment): bool => $payment->method === LedgerPaymentMethod::Plugin))));
        if ($references === []) {
            return [];
        }
        $purchaseOf = [];
        foreach (Checkout::query()->whereIn('charge_reference', $references)->whereNotNull('purchase_id')->orderBy('purchase_id')->get(['charge_reference', 'purchase_id']) as $checkout) {
            $purchaseOf[(string) $checkout->charge_reference] ??= (int) $checkout->purchase_id;
        }
        $purchases = Purchase::query()->whereKey(array_values(array_unique($purchaseOf)))->get()->keyBy('id');
        $paid = [];
        foreach ($payments as $payment) {
            $purchase = $payment->method === LedgerPaymentMethod::Plugin && isset($purchaseOf[$payment->reference]) ? $purchases->get($purchaseOf[$payment->reference]) : null;
            if ($purchase instanceof Purchase) {
                $paid[$payment->id] = new PaidPurchase($purchase, $this->stateOf($purchase));
            }
        }

        return $paid;
    }

    /**
     * The purchase as it stands now, locked for the transaction.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function locked(Purchase $purchase): Purchase
    {
        return Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * A purchase as its type's part is shown it.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function getDetails(Purchase $purchase): PurchaseContext
    {
        return $this->getDetailsOfEach([$purchase])[$purchase->id];
    }

    /**
     * Some purchases as their types' parts are shown them, as {@see getDetails()} reads one: their buyers, what
     * they made, their lines with the people they are for, and what was typed, each read once for them all.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return array<int, PurchaseContext> By the purchase's row key.
     */
    public function getDetailsOfEach(array $purchases): array
    {
        if ($purchases === []) {
            return [];
        }
        $buyerKeys = array_values(array_unique(array_filter(array_map(static fn (Purchase $purchase): ?int => $purchase->buyer_person_id, $purchases), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, Person> $buyers */
        $buyers = $buyerKeys === [] ? [] : Person::query()->whereKey($buyerKeys)->get()->keyBy('id')->all();
        $made = [];
        foreach (PurchaseMade::query()->whereIn('purchase_id', array_map(static fn (Purchase $purchase): int => $purchase->id, $purchases))->orderBy('position')->get() as $row) {
            $made[$row->purchase_id][] = new PurchaseMadeItem($row->type, $row->made_reference);
        }
        $lines = $this->linesOfEach($purchases);
        $details = $this->details->ofEach($purchases);
        $contexts = [];
        foreach ($purchases as $purchase) {
            $own = [];
            $donation = null;
            foreach ($lines[$purchase->id] as $line) {
                if (self::isAddedDonation($purchase, $line)) {
                    $donation = $line;
                } else {
                    $own[] = $line;
                }
            }
            $buyer = $purchase->buyer_person_id === null ? null : $buyers[$purchase->buyer_person_id] ?? null;
            $contexts[$purchase->id] = new PurchaseContext($purchase, $buyer, $details[$purchase->id], $own, $made[$purchase->id] ?? [], $donation);
        }

        return $contexts;
    }

    /**
     * A purchase as read now. An open purchase whose discount does not hold today is priced again, as
     * paying it would be ({@see self::withoutDeadCode()}), and answers that no code is applied where its code
     * is the one that does not hold, or where no line carries its discount because a discount that applied
     * by itself took more off; where that quote refuses, it answers the price it was kept at.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public function view(Purchase $purchase): PurchaseView
    {
        return $this->views([$purchase])[$purchase->id];
    }

    /**
     * Some purchases as read now, as {@see view()} reads one: what each fact of them asks of the database is
     * read once for them all, and the discounts of those open are judged against the same codes, discounts and
     * taxes read once, so a page of purchases costs what a page of one does (API-5). What each answers is
     * worked out for each, as it is alone.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return array<int, PurchaseView> By the purchase's row key.
     */
    public function views(array $purchases): array
    {
        if ($purchases === []) {
            return [];
        }
        $contexts = $this->getDetailsOfEach($purchases);
        $checkouts = [];
        foreach (Checkout::query()->whereIn('purchase_id', array_map(static fn (Purchase $purchase): int => $purchase->id, $purchases))->orderByDesc('id')->get(['purchase_id', 'public_id']) as $checkout) {
            $checkouts[(int) $checkout->purchase_id] ??= (string) $checkout->public_id;
        }
        $underWay = $this->chargesUnderWay($purchases);
        $known = new QuoteFacts;
        $states = [];
        $lines = [];
        $codesApplied = [];
        foreach ($purchases as $purchase) {
            $state = $this->stateWith($purchase, static fn (): bool => isset($underWay[$purchase->id]));
            $priced = $contexts[$purchase->id]->allLines();
            $codeKept = $purchase->discount_code_id !== null;
            if ($state === PurchaseState::Open) {
                $without = $this->withoutDeadCode($contexts[$purchase->id], false, $known);
                if ($without instanceof Refusal) {
                    $codeKept = false;
                } elseif ($without !== null) {
                    $codeKept = $without['codeId'] !== null;
                    $priced = $without['lines'];
                }
            }
            $states[$purchase->id] = $state;
            $lines[$purchase->id] = $priced;
            // A code kept but taking less off than a discount that applied by itself is not applied (PAY-17).
            $codesApplied[$purchase->id] = $codeKept && self::codeApplied($priced);
        }
        $agreements = $this->agreementStatesOfEach($contexts);
        $refunds = $this->refunds->ofEach($purchases, $states);
        $credits = $this->creditAppliedToEach($contexts, $states, $lines);
        $views = [];
        foreach ($purchases as $purchase) {
            $checkoutId = isset($checkouts[$purchase->id]) ? PublicId::fromText($checkouts[$purchase->id]) : null;
            $views[$purchase->id] = new PurchaseView(
                $purchase,
                $states[$purchase->id],
                $lines[$purchase->id],
                $agreements[$purchase->id],
                $checkoutId instanceof PublicId ? $checkoutId : null,
                $contexts[$purchase->id]->made,
                isset($underWay[$purchase->id]),
                $codesApplied[$purchase->id],
                $refunds[$purchase->id],
                $credits[$purchase->id],
            );
        }

        return $views;
    }

    /**
     * What of its buyer's credit comes off each of some purchases as read now (PAY-32), worked out as its
     * checkout and its completion work it out ({@see PurchaseCredits}): what it holds, no more than its total;
     * for one open that holds none, the least of what the buyer may spend now and its total, what each buyer may
     * spend read once for them all; nothing for a buyer not on record, for one not open that held none, and while
     * the column is pending.
     *
     * @param  array<int, PurchaseContext>  $contexts  The purchases, by their row keys.
     * @param  array<int, PurchaseState>  $states  Where each stands, by its row key.
     * @param  array<int, list<PricedLine>>  $lines  Each one's lines as read, by its row key.
     * @return array<int, int> By the purchase's row key, in minor units.
     */
    private function creditAppliedToEach(array $contexts, array $states, array $lines): array
    {
        $applied = array_map(static fn (PurchaseContext $context): int => 0, $contexts);
        if (! $this->creditColumn->isThere()) {
            return $applied;
        }
        $asked = [];
        foreach ($contexts as $key => $context) {
            $total = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines[$key]));
            if ($context->buyer === null || $total <= 0) {
                continue;
            }
            if ($context->purchase->credit_applied > 0) {
                $applied[$key] = min($context->purchase->credit_applied, $total);
            } elseif ($states[$key] === PurchaseState::Open) {
                $asked[$key] = [$context->buyer, $total];
            }
        }

        return array_replace($applied, $asked === [] ? [] : $this->ledger->creditAppliedToEach($asked));
    }

    /**
     * A purchase's kept lines priced again where a discount on them does not hold today (PAY-17, MEM-23):
     * the one rule of a discount that does not hold, by which every place that prices or
     * charges a purchase judges its kept lines. The code kept with it stops holding where its last use went
     * to another order, it ended, its days are past, it is not for this buyer, no line's person holds
     * the affiliation it is limited to, or this purchase's claim of it was released: the lines are priced without it.
     * A line that carries a discount that applied by itself is judged again too, since the affiliation it rests on
     * may have ended or run out: where pricing the lines again today, with the code where it holds, changes
     * them, the new price stands. The lines are the purchase's own and its donation, in their order, by the
     * one price quote.
     *
     * @param  PurchaseContext  $facts  The purchase.
     * @param  bool  $lockCode  Whether the code's row is read under the lock a claim takes, in the caller's
     *                          transaction, so a use another order claims at that moment is counted.
     * @param  ?QuoteFacts  $known  What a caller reading many purchases at once lets the code's row, the discounts
     *                              that apply by themselves and the taxes be read once for them all; null for none.
     * @return array{lines: list<PricedLine>, codeId: ?int}|Refusal|null The lines priced again, with the row key
     *                                                                   of the code still kept, null for none;
     *                                                                   or the refusal the price quote answers;
     *                                                                   null where every discount on them holds.
     */
    public function withoutDeadCode(PurchaseContext $facts, bool $lockCode, ?QuoteFacts $known = null): array|Refusal|null
    {
        $purchase = $facts->purchase;
        $lines = $facts->allLines();
        $byItself = array_filter($lines, static fn (PricedLine $line): bool => array_filter($line->adjustments, static fn (PriceAdjustment $adjustment): bool => $adjustment->rule === DiscountCodeRule::BY_ITSELF) !== []);
        if ($purchase->discount_code_id === null && $byItself === []) {
            return null;
        }
        $today = $this->days->today();
        $order = PurchasePrices::orderOf($purchase);
        $items = array_map(static fn (PricedLine $line): DueItem => $line->item, $lines);
        $holders = array_values(array_filter($this->redemptions->holderKeys(array_map(static fn (DueItem $item): ?string => $item->personId ?? $facts->buyer?->public_id, $items)), static fn (?int $key): bool => $key !== null));
        $codeHolds = $purchase->discount_code_id !== null && $this->redemptions->stillHolds($purchase->discount_code_id, $facts->buyer, $today, $order, $lockCode, $holders, $known);
        if ($codeHolds && $byItself === []) {
            return null;
        }
        $codeId = $codeHolds ? $purchase->discount_code_id : null;
        if ($items === []) {
            return ['lines' => [], 'codeId' => $codeId];
        }
        $code = $codeId === null ? null : $this->redemptions->byKey($codeId, $known)?->code;
        $priced = $this->prices->quote(new PriceRequest($items, $today, $facts->buyer?->public_id, $code, $order, $known));
        if ($priced instanceof Refusal) {
            return $priced;
        }
        if ($codeId === $purchase->discount_code_id && self::sameDiscounts($lines, $priced)) {
            return null;
        }

        return ['lines' => $priced, 'codeId' => $codeId];
    }

    /**
     * Whether a typed code applied to some lines: one of them carries its discount. A code kept with a
     * purchase that took less off than a discount that applied by itself carries none, and is not claimed.
     *
     * @param  list<PricedLine>  $lines  The lines as priced.
     */
    public static function codeApplied(array $lines): bool
    {
        foreach ($lines as $line) {
            foreach ($line->adjustments as $adjustment) {
                if ($adjustment->rule === DiscountCodeRule::NAME) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether two pricings of the same lines take the same off each, by the same rules.
     *
     * @param  list<PricedLine>  $kept  The lines as kept.
     * @param  list<PricedLine>  $again  The lines priced again.
     */
    private static function sameDiscounts(array $kept, array $again): bool
    {
        $shape = static fn (PricedLine $line): array => array_map(static fn (PriceAdjustment $adjustment): array => [$adjustment->rule, $adjustment->amount->amount], $line->adjustments);

        return array_map($shape, $kept) === array_map($shape, $again);
    }

    /**
     * Each agreement a purchase asks, with whether it is signed: kept with the purchase for a person it
     * will put on record, or current on the record of a buyer on record.
     *
     * @param  PurchaseContext  $facts  The purchase.
     * @return list<PurchaseAgreementState>
     */
    public function agreementStates(PurchaseContext $facts): array
    {
        return $this->agreementStatesOfEach([$facts->purchase->id => $facts])[$facts->purchase->id];
    }

    /**
     * Each agreement each of some purchases asks, with whether it is signed, as {@see agreementStates()} says it
     * for one: each type's part is asked once for its purchases among them, from what was read of them, and the
     * agreements of every version asked, and whether each buyer on record is current in theirs, are read once for
     * them all.
     *
     * @param  array<int, PurchaseContext>  $contexts  The purchases, by their row keys.
     * @return array<int, list<PurchaseAgreementState>> By the purchase's row key.
     *
     * @throws ModelNotFoundException When a version asked is of no agreement on record, which a version never is.
     */
    private function agreementStatesOfEach(array $contexts): array
    {
        $ofType = [];
        foreach ($contexts as $facts) {
            if ($facts->purchase->completed_at === null && $facts->purchase->unfulfilled_reason === null) {
                $ofType[$facts->purchase->type->value][] = $facts;
            }
        }
        $listed = [];
        foreach ($ofType as $ofOne) {
            $listed += $this->types->of($ofOne[0]->purchase->type)->listRequiredAgreementsOfEach($ofOne);
        }
        $askedOf = [];
        $versions = [];
        foreach ($contexts as $key => $facts) {
            $askedOf[$key] = array_slice($listed[$facts->purchase->id] ?? [], 0, self::MOST_AGREEMENTS);
            foreach ($askedOf[$key] as $asked) {
                $versions[] = $asked->version;
            }
        }
        $agreementOf = $this->repository->agreementsOf($versions);
        $onRecord = [];
        foreach ($askedOf as $key => $askedList) {
            foreach ($askedList as $place => $asked) {
                $agreement = $agreementOf[$asked->version->document_id] ?? throw (new ModelNotFoundException)->setModel(Document::class, [$asked->version->document_id]);
                if ($asked->attendee === 0 && $contexts[$key]->buyer !== null) {
                    $onRecord[$key.':'.$place] = [$contexts[$key]->buyer, $agreement];
                }
            }
        }
        $current = $this->agreements->isCurrentOfEach($onRecord, $this->days->now());
        $states = [];
        foreach ($askedOf as $key => $askedList) {
            $states[$key] = [];
            foreach ($askedList as $place => $asked) {
                $agreement = $agreementOf[$asked->version->document_id];
                $signed = $current[$key.':'.$place] ?? self::keptFor($contexts[$key]->details, $agreement->public_id, $asked->attendee) !== null;
                $states[$key][] = new PurchaseAgreementState($agreement->public_id, $asked->version->number, $asked->version->title, $asked->attendee, $asked->required, $signed, $asked->guardianSigns);
            }
        }

        return $states;
    }

    /**
     * Keep a signature of an agreement the purchase asks, for a person it will put on record, with the
     * moment it is signed. Inside the caller's transaction.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @param  string  $documentId  The id of the document that must be signed, the agreement.
     * @param  int  $versionNumber  The version read and signed.
     * @param  string  $nameAsSigned  The name as typed.
     * @param  int  $attendee  For whom: 0 for the buyer.
     * @return PurchaseView|Refusal A refusal with code `purchaseExpired` for a purchase that is not open;
     *                              `invalidArgument` for an agreement it does not ask for that attendee, or one a
     *                              buyer on record signs on their own record; `guardianNeeded` for one a
     *                              parent or guardian signs; `versionNotCurrent` for a
     *                              version that is not the current one.
     */
    public function sign(Purchase $purchase, string $documentId, int $versionNumber, string $nameAsSigned, int $attendee): PurchaseView|Refusal
    {
        $fresh = $this->locked($purchase);
        $state = $this->stateOf($fresh);
        if ($state !== PurchaseState::Open) {
            return self::notOpen($state);
        }
        // The agreement is held as a signature holds it, so a version deleted meanwhile is never the one kept (AGR-1).
        $agreement = $this->repository->find($documentId);
        if ($agreement !== null) {
            $this->repository->lockToSign($agreement);
        }
        $facts = $this->getDetails($fresh);
        if ($attendee === 0 && $facts->buyer !== null) {
            return StandardRefusals::invalidArgument(['attendee' => 'A buyer on record signs on their own record.'], 'A buyer on record signs with signAgreement, and the purchase reads their record.');
        }
        $asked = null;
        foreach ($this->types->of($fresh->type)->listRequiredAgreements($facts) as $one) {
            if ($one->attendee === $attendee && $this->repository->agreementOf($one->version)->public_id === $documentId) {
                $asked = $one;
            }
        }
        if ($asked === null || $facts->details === null) {
            return StandardRefusals::invalidArgument(['documentId' => 'This purchase does not ask this agreement for this person.'], 'The purchase asks no such agreement for the attendee: read its agreements.');
        }
        if ($asked->guardianSigns) {
            return new Refusal(RefusalCode::GuardianNeeded, 'A parent or guardian signs this for a person under 18. You are registered all the same.', 'The attendee is under 18 and the buyer is not their guardian, so a guardian on record signs it.');
        }
        if ($asked->version->number !== $versionNumber) {
            return new Refusal(
                RefusalCode::VersionNotCurrent,
                'A newer version of this agreement has been published. Read and sign that one.',
                "Version {$versionNumber} of {$documentId} is not the current one; version {$asked->version->number} is.",
                ['versionNumber' => "Version {$asked->version->number} is the current one."],
            );
        }
        $now = $this->days->now();
        $this->details->keep($fresh, $facts->details->withSignature(new KeptSignature($documentId, $versionNumber, $attendee, $nameAsSigned, $now)), $now);
        $this->log->info('A purchase\'s agreement signed', ['purchaseId' => $fresh->public_id, 'documentId' => $documentId, 'versionNumber' => $versionNumber]);

        return $this->view($fresh);
    }

    /**
     * Cancel an unpaid purchase, and delete what was typed. Inside the caller's transaction. One
     * that is not open is answered as it stands.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @return PurchaseView|Refusal A refusal with code `paymentUnderWay` while a charge for it is not settled.
     */
    public function cancel(Purchase $purchase): PurchaseView|Refusal
    {
        $fresh = $this->locked($purchase);
        if ($this->stateOf($fresh) !== PurchaseState::Open) {
            return $this->view($fresh);
        }
        if ($this->chargeUnderWay($fresh)) {
            return self::underWay();
        }
        $this->endAsCanceled($fresh);

        return $this->view($fresh);
    }

    /**
     * Why a purchase, locked, cannot be paid or completed now; null where it can: it is not open or its
     * time has run out, a charge for it is under way, a required agreement is not signed, or its type
     * refuses. Whether there is something to pay is the caller's to ask.
     *
     * @param  Purchase  $purchase  The purchase, locked, its type's locks taken.
     * @return ?Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`, `agreementNeeded` naming the
     *                  agreements in `fields`, or what the type answers.
     */
    public function refusalToPay(Purchase $purchase): ?Refusal
    {
        $first = $this->refusalToPayFirst($purchase);
        if ($first !== null) {
            return $first;
        }
        $facts = $this->getDetails($purchase);
        $missing = [];
        foreach ($this->agreementStates($facts) as $agreement) {
            if ($agreement->required && ! $agreement->signed) {
                $missing[$agreement->documentId] = 'This agreement is to be read and signed first.';
            }
        }
        if ($missing !== []) {
            return new Refusal(RefusalCode::AgreementNeeded, 'An agreement still needs to be read and signed before this is paid.', 'A required agreement the purchase asks is not signed: read its agreements.', $missing);
        }

        return $this->types->of($purchase->type)->checkAvailable($facts);
    }

    /**
     * The first of the checks of paying a purchase, locked: that it is open with its time ahead, and that
     * no charge for it is under way; null where both hold.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @return ?Refusal A refusal with code `purchaseExpired` or `paymentUnderWay`.
     */
    public function refusalToPayFirst(Purchase $purchase): ?Refusal
    {
        $state = $this->stateOf($purchase);
        if ($state !== PurchaseState::Open) {
            return self::notOpen($state);
        }
        if ($this->chargeUnderWay($purchase)) {
            return self::underWay();
        }

        return $purchase->expires_at <= $this->days->now() ? self::notOpen(PurchaseState::Expired) : null;
    }

    /**
     * The checkout guard's attempt for paying a purchase: the caller's address, the email typed, the session
     * it buys seats at, and, for a buyer signed in and buying for themselves, the buyer.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $address  The caller's address.
     * @param  bool  $buyerSignedIn  Whether the buyer is the person signed in and started it themselves.
     */
    public function attemptOf(Purchase $purchase, string $address, bool $buyerSignedIn): CheckoutAttempt
    {
        $facts = $this->getDetails($purchase);

        return new CheckoutAttempt(
            $address,
            $facts->details?->email,
            null,
            $this->types->of($purchase->type)->getSessionId($facts),
            $buyerSignedIn ? $facts->buyer?->public_id : null,
        );
    }

    /**
     * End a purchase as canceled. What was typed is kept for the purge, which deletes it a set time after,
     * so a payment that still arrives late for it can be refunded and its buyer told (PAY-24).
     *
     * @param  Purchase  $purchase  The purchase, locked.
     */
    public function endAsCanceled(Purchase $purchase): void
    {
        $purchase->canceled_at = CarbonImmutable::instance($this->days->now());
        $purchase->save();
        $this->log->info('Purchase canceled', ['purchaseId' => $purchase->public_id]);
    }

    /**
     * A purchase's lines as priced, in order.
     *
     * @param  Purchase  $purchase  The purchase.
     * @return list<PricedLine>
     */
    public function linesOf(Purchase $purchase): array
    {
        return $this->linesOfEach([$purchase])[$purchase->id];
    }

    /**
     * Each of some purchases' lines as priced, in order, as {@see linesOf()} reads them for one: the lines and the
     * people they are for read once for them all.
     *
     * @param  list<Purchase>  $purchases  The purchases.
     * @return array<int, list<PricedLine>> By the purchase's row key, for each asked.
     */
    private function linesOfEach(array $purchases): array
    {
        $lines = [];
        foreach ($purchases as $purchase) {
            $lines[$purchase->id] = [];
        }
        $rows = PurchaseLine::query()->whereIn('purchase_id', array_keys($lines))->orderBy('position')->get();
        $keys = array_values(array_unique(array_filter($rows->pluck('person_id')->all(), static fn (mixed $key): bool => $key !== null)));
        $people = $keys === [] ? [] : Person::query()->whereIn('id', $keys)->pluck('public_id', 'id')->all();
        $currencies = [];
        foreach ($purchases as $purchase) {
            $currencies[$purchase->id] = $purchase->currency;
        }
        foreach ($rows as $row) {
            $lines[$row->purchase_id][] = self::pricedOf($row, $currencies[$row->purchase_id], $row->person_id === null ? null : (string) $people[$row->person_id]);
        }

        return $lines;
    }

    /**
     * Whether a line of a purchase is the donation its buyer added (PAY-18): a donation line of a purchase
     * of any type but an item's, whose donation, where its item is one, is its own line.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  PricedLine  $line  One of its lines.
     */
    public static function isAddedDonation(Purchase $purchase, PricedLine $line): bool
    {
        return $purchase->type !== PurchaseType::Item && $line->item->type === InvoiceLineType::Donation;
    }

    /**
     * Keep a purchase's lines as priced again, with its new total and the discount code kept with it,
     * inside the caller's transaction: each line is written at its place, and a line past the last is
     * removed.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @param  list<PricedLine>  $lines  Its lines, in the order they are invoiced.
     * @param  ?int  $discountCodeId  The row key of the code kept with it; null for none.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function keepPrice(Purchase $purchase, array $lines, ?int $discountCodeId): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A purchase\'s price is kept inside the transaction that priced it.');
        }
        $stored = [];
        foreach (PurchaseLine::query()->where('purchase_id', $purchase->id)->orderBy('position')->lockForUpdate()->get() as $row) {
            $stored[$row->position] = $row;
        }
        $people = self::personKeysOf($lines);
        foreach ($lines as $position => $line) {
            $row = $stored[$position] ?? new PurchaseLine;
            $row->fill(self::lineAttributes($purchase, $position, $line, $people));
            $row->save();
            unset($stored[$position]);
        }
        foreach ($stored as $row) {
            $row->delete();
        }
        $purchase->discount_code_id = $discountCodeId;
        $purchase->total_amount = array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $lines));
        $purchase->save();
        $this->log->info('A purchase priced again', ['purchaseId' => $purchase->public_id, 'total' => $purchase->total_amount, 'lines' => count($lines)]);
    }

    /**
     * A line priced again as it was, with what a placing made it for: its own words and term where given.
     *
     * @param  PricedLine  $line  The line as priced.
     * @param  DueItem  $item  What placing made it for.
     */
    public static function placedLine(PricedLine $line, DueItem $item): PricedLine
    {
        $for = new DueItem($line->item->type, $item->forId, $item->words, $line->item->amount, $item->term ?? $line->item->term, $line->item->taxClassKey, classOfType: $line->item->classOfType, personId: $line->item->personId, discountable: $line->item->discountable);

        return new PricedLine($for, $line->adjustments, $line->taxes, $line->taxClassKey);
    }

    /**
     * The refusal of a purchase that is not open, in words that say why: paid already, canceled, or its
     * time ran out.
     *
     * @param  PurchaseState  $state  Where it stands; any state but open.
     */
    public static function notOpen(PurchaseState $state): Refusal
    {
        $words = match ($state) {
            PurchaseState::Completed, PurchaseState::Unfulfilled => "You've paid for this already, so there's nothing more to pay.",
            PurchaseState::Canceled => 'This was canceled, so it can\'t be paid. Start again.',
            PurchaseState::Open, PurchaseState::Expired => 'The time to pay for this has expired. Start again.',
        };

        return new Refusal(RefusalCode::PurchaseExpired, $words, "The purchase is no longer open: it is {$state->value}.");
    }

    /**
     * The refusal of a purchase a charge is paying now.
     */
    public static function underWay(): Refusal
    {
        return new Refusal(RefusalCode::PaymentUnderWay, 'The payment for this is still going through. Wait for it to finish.', 'A charge for the purchase is ordered and not yet settled.');
    }

    /**
     * The states of an unsettled charge.
     *
     * @return list<string>
     */
    public static function unsettled(): array
    {
        return [PaymentsChargeState::Ordered->value, PaymentsChargeState::Sending->value, PaymentsChargeState::Pending->value];
    }

    /**
     * The signature kept for an agreement and an attendee; null for none.
     *
     * @param  ?PurchaseDetails  $details  What was typed.
     * @param  string  $documentId  The id of the document that must be signed, the agreement.
     * @param  int  $attendee  For whom.
     */
    public static function keptFor(?PurchaseDetails $details, string $documentId, int $attendee): ?KeptSignature
    {
        foreach ($details === null ? [] : $details->signatures as $signature) {
            if ($signature->documentId === $documentId && $signature->attendee === $attendee) {
                return $signature;
            }
        }

        return null;
    }

    /**
     * Replace an earlier purchase, inside the caller's transaction and under its lock, before a new one is
     * opened: one open is canceled, and one that is not open is left as it is. The caller has proven its
     * secret, or the purchase is the signed-in buyer's own ({@see openOfBuyer()}).
     *
     * @param  Purchase  $purchase  The earlier purchase.
     * @return ?Refusal A refusal with code `paymentUnderWay` while a charge for it is not settled; null otherwise.
     */
    public function replace(Purchase $purchase): ?Refusal
    {
        $fresh = $this->locked($purchase);
        if ($this->stateOf($fresh) !== PurchaseState::Open) {
            return null;
        }
        if ($this->chargeUnderWay($fresh)) {
            return self::underWay();
        }
        $this->endAsCanceled($fresh);
        $this->log->info('A purchase was replaced', ['purchaseId' => $fresh->public_id]);

        return null;
    }

    /**
     * The purchases a buyer on record holds open now for one subject, oldest first, for the type's part to
     * replace when the buyer, signed in, starts another.
     *
     * @param  Person  $buyer  The buyer.
     * @param  PurchaseSubject  $subject  What they buy from.
     * @return list<Purchase>
     */
    public function openOfBuyer(Person $buyer, PurchaseSubject $subject): array
    {
        return array_values($this->openNow()->where('buyer_person_id', $buyer->id)->where('subject_type', $subject->type->value)
            ->where('subject_reference', $subject->id)->orderBy('id')->get()->all());
    }

    /**
     * Of some purchases by their public ids, those whose claim of a discount code counts as a use now: the
     * answer for a claim a purchase made (PAY-17), worked out when asked and never stored. A purchase
     * completed keeps its use. One open keeps it only while a checkout of it can still be paid: one
     * uncompleted whose time at the payment company has not run out, or one whose charge is not settled. A
     * claim made when a checkout was begun so stops counting the moment that checkout expires or its charge
     * fails or is dropped, and when the purchase expires, is canceled or ends unfulfilled, whichever comes
     * first, with no sweep. A purchase can be live again: a checkout begun or tried again claims under the
     * code's lock ({@see PurchasePrices::claim()}), so its type claims again.
     *
     * @param  list<string>  $publicIds  The purchases' public ids.
     * @return list<string> Those of them whose claim counts.
     */
    public function claimsCounting(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $now = $this->days->now()->format(self::MOMENT_FORMAT);
        $unsettled = self::unsettled();
        $open = $this->openNow()->whereIn('public_id', $publicIds)
            ->where(static function (Builder $payable) use ($now, $unsettled): void {
                $payable->whereExists(static function (QueryBuilder $checkout) use ($now): void {
                    $checkout->from('checkouts')->whereColumn('checkouts.purchase_id', 'purchases.id')->whereNull('checkouts.completed_at')
                        ->where(static function (QueryBuilder $running) use ($now): void {
                            $running->whereNull('checkouts.expires_at')->orWhere('checkouts.expires_at', '>=', $now);
                        });
                })->orWhereExists(static function (QueryBuilder $charge) use ($unsettled): void {
                    $charge->from('checkouts')->join('charges', 'charges.public_id', '=', 'checkouts.charge_reference')
                        ->whereColumn('checkouts.purchase_id', 'purchases.id')->whereIn('charges.state', $unsettled);
                });
            })->pluck('public_id')->all();
        $completed = Purchase::query()->whereIn('public_id', $publicIds)->whereNotNull('completed_at')->whereNull('unfulfilled_reason')->pluck('public_id')->all();

        return array_values(array_unique(array_map(strval(...), [...$open, ...$completed])));
    }

    /**
     * The purchases open now, as {@see stateOf()} works it out, for a type's part to count what its open
     * purchases hold, as the seats held at a session.
     *
     * @return Builder<Purchase>
     */
    public function openNow(): Builder
    {
        return self::openAt($this->days->now());
    }

    /**
     * The keyed digest a caller's address is kept as on a purchase, for a type's part to count what one
     * address was given, as free seats at one session: of the address as every limit counts it, an IPv6
     * address by its /64, so one caller's many addresses are one. The address itself is never kept.
     *
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it, or as a limit counts it.
     */
    public function addressDigest(string $callerAddress): string
    {
        return $this->digest('address:'.SourceLimiter::countedAs(trim($callerAddress)));
    }

    /**
     * The keyed digest an email typed is kept as on a purchase, ignoring case and the spaces around it, for
     * a type's part to find the open purchases of one email: the email itself is never kept.
     *
     * @param  string  $email  The email typed.
     */
    public function emailDigest(#[\SensitiveParameter] string $email): string
    {
        return $this->digest('email:'.mb_strtolower(trim($email)));
    }

    /**
     * Whether a purchase was made with an email, ignoring case and the spaces around it: its keyed digest is
     * the one the purchase keeps. False for a purchase no email was typed for.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  string  $email  The email.
     */
    public function holdsEmail(Purchase $purchase, #[\SensitiveParameter] string $email): bool
    {
        return $purchase->email_digest !== null && hash_equals($purchase->email_digest, $this->emailDigest($email));
    }

    /**
     * The purchases open at a moment: neither completed, canceled nor unfulfilled, and with their time ahead
     * or a charge for them not settled. The one query of an open purchase, which what a purchase holds of
     * its buyer's credit asks too ({@see PurchaseCreditHolds}).
     *
     * @param  \DateTimeImmutable  $now  The time now.
     * @return Builder<Purchase>
     */
    public static function openAt(\DateTimeImmutable $now): Builder
    {
        $unsettled = self::unsettled();

        return Purchase::query()->whereNull('completed_at')->whereNull('canceled_at')->whereNull('unfulfilled_reason')
            ->where(static function (Builder $open) use ($now, $unsettled): void {
                $open->where('expires_at', '>', $now->format(self::MOMENT_FORMAT))
                    ->orWhereExists(static function (QueryBuilder $charge) use ($unsettled): void {
                        $charge->from('checkouts')->join('charges', 'charges.public_id', '=', 'checkouts.charge_reference')
                            ->whereColumn('checkouts.purchase_id', 'purchases.id')->whereIn('charges.state', $unsettled);
                    });
            });
    }

    /**
     * The refusal past a bound on open purchases.
     *
     * @param  string  $which  Which bound: the email's or the address's.
     */
    private function overLimit(string $which): Refusal
    {
        $this->log->warning('A purchase was refused past the bound on open purchases', ['bound' => $which]);
        $over = StandardRefusals::overLimit();

        return new Refusal($over->code, 'Too many of these are waiting to be paid. Finish or cancel one first, or wait for it to expire.', 'The bound on open purchases for the '.$which.' is reached (SEC-13).');
    }

    /**
     * A keyed digest of a value, so the bounds count it and the value itself is never kept.
     *
     * @param  string  $value  The value, with what it is in front.
     */
    private function digest(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $value, $this->keyring->derivedKey(new KeyPurpose(self::DIGEST_PURPOSE_NAME, 1)));
    }

    /**
     * A priced line as a line of the purchase.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  int  $position  Its place.
     * @param  PricedLine  $line  The line.
     * @param  array<string, int>  $people  The row keys of the people the lines name, by public id.
     */
    private static function lineOf(Purchase $purchase, int $position, PricedLine $line, array $people): PurchaseLine
    {
        return new PurchaseLine(self::lineAttributes($purchase, $position, $line, $people));
    }

    /**
     * The row keys of the people some lines name as the person each is for, by public id, in one read; a
     * person not on record is left out, and their line names nobody.
     *
     * @param  list<PricedLine>  $lines  The lines.
     * @return array<string, int>
     */
    private static function personKeysOf(array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (PricedLine $line): ?string => $line->item->personId, $lines), static fn (?string $id): bool => $id !== null)));

        return $ids === [] ? [] : array_map(static fn (mixed $key): int => (int) $key, Person::query()->whereIn('public_id', $ids)->pluck('id', 'public_id')->all());
    }

    /**
     * What a priced line is kept as, as a line of the purchase.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  int  $position  Its place.
     * @param  PricedLine  $line  The line.
     * @param  array<string, int>  $people  The row keys of the people the lines name, by public id.
     * @return array<string, mixed>
     */
    private static function lineAttributes(Purchase $purchase, int $position, PricedLine $line, array $people): array
    {
        return [
            'person_id' => $line->item->personId === null ? null : ($people[$line->item->personId] ?? null),
            'discountable' => $line->item->discountable,
            'purchase_id' => $purchase->id,
            'position' => $position,
            'type' => $line->item->type,
            'for_reference' => $line->item->forId,
            'words' => $line->item->words,
            'list_amount' => $line->item->amount->amount,
            'starts_on' => $line->item->term?->startsOn,
            'ends_on' => $line->item->term?->endsOn,
            'tax_class_key' => $line->taxClassKey,
            'adjustments' => array_map(static fn (PriceAdjustment $adjustment): array => ['amount' => $adjustment->amount->amount, 'reason' => $adjustment->reason, 'rule' => $adjustment->rule], $line->adjustments),
            'taxes' => array_map(static fn (LineTax $tax): array => ['name' => $tax->name, 'rateMillionths' => $tax->rateMillionths, 'amount' => $tax->amount->amount], $line->taxes),
        ];
    }

    /**
     * A line of a purchase as the priced line it was.
     *
     * @param  PurchaseLine  $row  The line.
     * @param  string  $currency  The purchase's currency.
     * @param  ?string  $personId  The public id of the person the line is for; null for the buyer.
     */
    private static function pricedOf(PurchaseLine $row, string $currency, ?string $personId): PricedLine
    {
        $term = $row->starts_on === null ? null : new LineTerm(substr($row->starts_on, 0, 10), $row->ends_on === null ? null : substr($row->ends_on, 0, 10));
        // The line keeps the class it was priced in, its person and whether a discount may come off it, so
        // pricing it again, as a code does, taxes and discounts it the same.
        $item = new DueItem($row->type, $row->for_reference, $row->words, new Money($row->list_amount, $currency), $term, $row->tax_class_key, personId: $personId, discountable: $row->discountable);

        return new PricedLine(
            $item,
            array_map(static fn (array $adjustment): PriceAdjustment => new PriceAdjustment(new Money($adjustment['amount'], $currency), $adjustment['reason'], $adjustment['rule']), $row->adjustments),
            array_map(static fn (array $tax): LineTax => new LineTax($tax['name'], $tax['rateMillionths'], new Money($tax['amount'], $currency)), $row->taxes),
            $row->tax_class_key,
        );
    }
}
