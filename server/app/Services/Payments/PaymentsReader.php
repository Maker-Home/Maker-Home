<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Memberships\MembershipStandings;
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
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What the payments part's answers read (docs/design.md PAY-3, PAY-16, PAY-20): a charge with what it pays
 * and the payment it made, and a person's saved methods, each with whether it runs out before the next
 * renewal it would pay. Nothing here is stored: the next renewal is the day after the last day paid for
 * of each live membership the person pays for here, and a method runs out on the last day of the month
 * it expires in.
 */
final readonly class PaymentsReader
{
    /**
     * @param  LedgerReader  $ledger  The payment a charge made.
     * @param  PaymentMethods  $methods  The methods' plugins.
     * @param  MembershipStandings  $standings  The last day each membership was paid for.
     * @param  MembershipDays  $days  Today.
     * @param  CursorPager  $pager  Pages a person's methods.
     * @param  StuckAge  $stuck  Whether a charge is stuck.
     * @param  IntegrationKeyService  $keys  The integration key that ordered a charge.
     */
    public function __construct(
        private LedgerReader $ledger,
        private PaymentMethods $methods,
        private MembershipStandings $standings,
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
        $payer = $charge->person_id === null ? null : Person::query()->whereKey($charge->person_id)->firstOrFail();
        $parts = ChargeLine::query()->where('charge_id', $charge->id)->orderBy('position')->get();
        $lines = InvoiceLine::query()->whereIn('id', $parts->pluck('invoice_line_id')->all())->get()->keyBy('id');
        $invoices = Invoice::query()->whereIn('id', $lines->pluck('invoice_id')->all())->get()->keyBy('id');
        $paid = [];
        foreach ($parts as $part) {
            $line = $lines->get($part->invoice_line_id);
            $invoice = $line instanceof InvoiceLine ? $invoices->get($line->invoice_id) : null;
            if ($line instanceof InvoiceLine && $invoice instanceof Invoice) {
                $paid[] = ['invoiceId' => $invoice->publicId(), 'lineId' => $line->publicId(), 'amount' => $part->amount];
            }
        }
        $method = $this->methods->byKey($charge->payment_method_id);
        $payment = $this->ledger->paymentByReference($charge->public_id);
        $orderedBy = $charge->ordered_by_person_id === null ? null : Person::query()->whereKey($charge->ordered_by_person_id)->first();

        $purchase = $charge->payment_method_id !== null ? null : Purchase::query()->whereIn('id', Checkout::query()->where('charge_reference', $charge->public_id)->select('purchase_id'))->first();

        return new ChargeView($charge, $payer, $paid, $method?->publicId(), $payment?->publicId(), $orderedBy?->publicId(), $this->keys->publicIdOf($charge->ordered_by_integration_key_id), $purchase?->publicId(), $this->stuck->charge($charge));
    }

    /**
     * One page of a person's saved methods: the one renewals are charged to.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page.
     * @return Page<SavedMethodView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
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
            $views[] = new SavedMethodView($method, $person->publicId(), $plugin->publicId(), $plugin->name, self::runsOutBefore($method, $nextRenewal));
        }

        return new Page($views, $found->nextCursor);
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
        foreach ($this->standings->factsOf($memberships) as $facts) {
            $paidThrough = $facts->paidThrough();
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
    private static function runsOutBefore(PaymentMethod $method, ?string $day): bool
    {
        if ($day === null || $method->expiry_month === null || $method->expiry_year === null) {
            return false;
        }
        $lastDay = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $method->expiry_year, $method->expiry_month)))->modify('last day of this month')->format('Y-m-d');

        return $lastDay < $day;
    }
}
