<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\People\PersonRepository;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;

/**
 * The amount a member's page shows before it registers them, worked out as the price quote works it out
 * (docs/design.md EVT-3, PAY-17, PAY-32): a seat, and the materials fee where the session has one, for each
 * person the call registers, each priced for that person by the quote's own entries, with the donation and the discount code it sends, priced together, the payer's
 * credit taken off. A registration with anything to pay sends it as `expectedTotal`, or is refused, so the
 * tests that register through the operation send it as a client does. It is asked of the quote's own
 * service, so a test that counts the refusals of a code counts only the registration's.
 */
trait QuotedRegistrations
{
    /**
     * The field `expectedTotal` as the page sends it, the quote's `amountDue`; empty where the session costs
     * nothing or the quote refuses, which the registration then refuses in its own words.
     *
     * @param  Session  $session  The session.
     * @param  Person  $payer  Who pays: the caller.
     * @param  list<string>  $attendeeIds  The public ids of the other people the call registers with the person, each seat priced for its person.
     * @param  ?string  $code  The discount code the call sends; null for none.
     * @param  ?array{itemPriceId: string, amount?: array{amount: int, currency: string}}  $donation  The donation the call sends; null for none.
     * @param  list<string>  $levelIds  The pricing level of each person's seat, the payer first, as the call sends them; none for a session of one level.
     * @return array<string, array{amount: int, currency: string}>
     */
    protected function shownTotal(Session $session, Person $payer, array $attendeeIds = [], ?string $code = null, ?array $donation = null, array $levelIds = []): array
    {
        $things = $this->app->make(QuotableThings::class);
        $day = $this->app->make(MembershipDays::class)->today();
        $people = [$payer, ...array_map(fn (string $id): Person => $this->app->make(PersonRepository::class)->find($id) ?? throw new \LogicException('A child named is on file.'), $attendeeIds)];
        $items = [];
        foreach ($people as $place => $person) {
            foreach ([InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee] as $type) {
                $item = $things->find($type, new QuoteAsk($session->public_id, null, $day, $person, $levelIds[$place] ?? null));
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }
        if (array_sum(array_map(static fn (DueItem $item): int => $item->amount->amount, $items)) <= 0 && $donation === null) {
            return [];
        }
        if ($donation !== null) {
            $amount = isset($donation['amount']) ? new Money($donation['amount']['amount'], $donation['amount']['currency']) : null;
            $item = $things->find(InvoiceLineType::Donation, new QuoteAsk($donation['itemPriceId'], $amount, $day));
            if ($item === null) {
                return [];
            }
            $items[] = $item;
        }
        $lines = $this->app->make(PriceQuotes::class)->quote(new PriceRequest($items, $day, $payer->public_id, $code));
        if (! is_array($lines) || $lines === []) {
            return [];
        }
        $total = 0;
        foreach ($lines as $line) {
            $total += $line->total()->amount;
        }
        $currency = $lines[0]->total()->currency;
        $due = $total - $this->app->make(LedgerReader::class)->creditApplied($payer, $total);

        return ['expectedTotal' => ['amount' => $due, 'currency' => $currency]];
    }
}
