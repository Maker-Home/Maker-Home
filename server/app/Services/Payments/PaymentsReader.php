<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Payments\ChargeView;
use App\Support\Payments\SavedMethodView;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the payments part's answers read (docs/design.md PAY-3, PAY-16, PAY-20): a charge with what it pays
 * and the payment it made, and a person's saved methods, each with whether it expires before the next
 * renewal it would pay. Nothing here is stored: the next renewal is the day after the last day paid for
 * of each live membership the person pays for here, and a method expires on the last day of the month
 * it expires in.
 */
final readonly class PaymentsReader
{
    /**
     * @param  LedgerReader  $ledger  The payment a charge made.
     * @param  PaymentMethods  $methods  The methods' plugins.
     * @param  MembershipStatuses  $statuses  The last day each membership was paid for.
     * @param  MembershipDays  $days  Today.
     * @param  CursorPager  $pager  Pages a person's methods.
     * @param  StuckAge  $stuck  Whether a charge is stuck.
     * @param  IntegrationKeyService  $keys  The integration key that ordered a charge.
     */
    public function __construct(
        private LedgerReader $ledger,
        private PaymentMethods $methods,
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private CursorPager $pager,
        private StuckAge $stuck,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * A charge with what it pays.
     *
     * @param  Charge  $charge  The charge: a purchase's charge before its buyer is on record names no payer,
     *                          and names its purchase.
     */
    public function chargeView(Charge $charge): ChargeView
    {
        return $this->chargeViews([$charge])[0];
    }

    /**
     * Some charges each with what it pays, as {@see ChargeView()} reads one: each fact of them all read once
     * for them all, so a page of charges costs what one does.
     *
     * @param  list<Charge>  $charges  The charges.
     * @return list<ChargeView> In the order given.
     */
    public function chargeViews(array $charges): array
    {
        if ($charges === []) {
            return [];
        }
        $peopleKeys = [];
        foreach ($charges as $charge) {
            $peopleKeys[] = $charge->person_id;
            $peopleKeys[] = $charge->ordered_by_person_id;
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_filter($peopleKeys, static fn (?int $key): bool => $key !== null))))->get()->keyBy('id');
        $parts = [];
        foreach (ChargeLine::query()->whereIn('charge_id', array_map(static fn (Charge $charge): int => $charge->id, $charges))->orderBy('charge_id')->orderBy('position')->get() as $part) {
            $parts[$part->charge_id][] = $part;
        }
        $lines = InvoiceLine::query()->whereIn('id', array_values(array_unique(array_merge([], ...array_map(static fn (array $of): array => array_map(static fn (ChargeLine $part): int => $part->invoice_line_id, $of), array_values($parts))))))->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', array_values(array_unique($lines->pluck('invoice_id')->all())))->get()->keyBy('id');
        $methods = $this->methods->byKeys(array_map(static fn (Charge $charge): ?int => $charge->payment_method_id, $charges));
        $payments = $this->ledger->paymentsByReference(array_map(static fn (Charge $charge): string => $charge->public_id, $charges));
        $keys = $this->keys->referencesOf(array_map(static fn (Charge $charge): ?int => $charge->ordered_by_integration_key_id, $charges));
        $purchases = $this->purchasesOf(array_values(array_filter($charges, static fn (Charge $charge): bool => $charge->payment_method_id === null)));

        return array_map(function (Charge $charge) use ($people, $parts, $lines, $invoices, $methods, $payments, $keys, $purchases): ChargeView {
            $payer = $charge->person_id === null ? null : ($people->get($charge->person_id) ?? throw new \LogicException('A charge names a payer on file.'));
            $paid = [];
            foreach ($parts[$charge->id] ?? [] as $part) {
                $line = $lines->get($part->invoice_line_id);
                $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
                if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                    $paid[] = ['invoiceId' => $invoice->publicId(), 'lineId' => $line->publicId(), 'amount' => $part->amount];
                }
            }
            $method = $charge->payment_method_id === null ? null : ($methods[$charge->payment_method_id] ?? null);
            $orderedBy = $charge->ordered_by_person_id === null ? null : $people->get($charge->ordered_by_person_id);

            return new ChargeView($charge, $payer, $paid, $method?->publicId(), ($payments[$charge->public_id] ?? null)?->publicId(), $orderedBy?->publicId(), $charge->ordered_by_integration_key_id === null ? null : ($keys[$charge->ordered_by_integration_key_id] ?? null), $purchases[$charge->public_id] ?? null, $this->stuck->charge($charge));
        }, $charges);
    }

    /**
     * The purchase each of some charges with no saved method was made for: the one whose checkout names the
     * charge, the first made where more than one does.
     *
     * @param  list<Charge>  $charges  The charges.
     * @return array<string, PublicId> The purchase's id by the charge's public id; a charge of no purchase is left out.
     */
    private function purchasesOf(array $charges): array
    {
        if ($charges === []) {
            return [];
        }
        $purchaseOf = [];
        foreach (Checkout::query()->whereIn('charge_reference', array_map(static fn (Charge $charge): string => $charge->public_id, $charges))->whereNotNull('purchase_id')->orderBy('purchase_id')->get(['charge_reference', 'purchase_id']) as $checkout) {
            $purchaseOf[(string) $checkout->charge_reference] ??= (int) $checkout->purchase_id;
        }
        $purchases = Purchase::query()->whereKey(array_values(array_unique($purchaseOf)))->get()->keyBy('id');
        $ids = [];
        foreach ($purchaseOf as $reference => $key) {
            $purchase = $purchases->get($key);
            if ($purchase instanceof Purchase) {
                $ids[$reference] = $purchase->publicId();
            }
        }

        return $ids;
    }

    /**
     * One page of a person's saved methods: the one renewals are charged to.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page.
     * @return Page<SavedMethodView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function savedMethods(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = PaymentMethod::query()->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->orderBy('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        $nextRenewal = $this->nextRenewal($person);
        $methods = array_values(array_filter($found->items, static fn (mixed $method): bool => $method instanceof PaymentMethod));
        $plugins = $this->methods->pluginRecords(array_map(static fn (PaymentMethod $method): int => $method->plugin_id, $methods));
        $views = [];
        foreach ($methods as $method) {
            $plugin = $plugins[$method->plugin_id];
            $views[] = new SavedMethodView($method, $person->publicId(), $plugin->publicId(), $plugin->name, self::expiresBefore($method, $nextRenewal));
        }

        return $found->withItems($views);
    }

    /**
     * The next day a live membership the person pays for here renews: the day after its last day paid
     * for, the soonest of them; null where none renews.
     *
     * @param  Person  $person  The payer.
     */
    public function nextRenewal(Person $person): ?string
    {
        $today = $this->days->today();
        $memberships = array_values(Membership::query()->where('payer_person_id', $person->id)->where('billed_by', MembershipBiller::Here->value)->whereNull('canceled_at')
            ->where(static fn (Builder $query): Builder => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->orderBy('id')->get()->all());
        $soonest = null;
        foreach ($this->statuses->getDetailsByMembership($memberships) as $details) {
            $paidThrough = $details->paidThrough();
            if ($paidThrough === null) {
                continue;
            }
            $renews = $this->days->dayOf($this->days->momentOf($paidThrough)->modify('+1 day'));
            $soonest = $soonest === null || $renews < $soonest ? $renews : $soonest;
        }

        return $soonest;
    }

    /**
     * Whether a method expires before a day: it works through the last day of the month it expires in.
     *
     * @param  PaymentMethod  $method  The method.
     * @param  ?string  $day  The day, `Y-m-d`; null for none.
     */
    private static function expiresBefore(PaymentMethod $method, ?string $day): bool
    {
        if ($day === null || $method->expiry_month === null || $method->expiry_year === null) {
            return false;
        }
        $lastDay = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $method->expiry_year, $method->expiry_month)))->modify('last day of this month')->format('Y-m-d');

        return $lastDay < $day;
    }
}
