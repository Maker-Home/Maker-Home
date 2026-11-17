<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Capabilities\PaymentSettlement;
use App\Enums\Integrations\Capability;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Payment;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\ReadIn\Payouts;
use App\Support\Api\PageRequest;
use App\Support\Memberships\Money;
use Psr\Clock\ClockInterface;

/**
 * A chapter of the sample set: the payouts of the development payment plugin, as the reading job writes a
 * payment company's (docs/design.md PAY-14, PAY-51), so a development site has payouts to compare with
 * the ledger. The payments the set took through a plugin are paid out a week at a time, Monday to Sunday
 * in UTC, a payout for each currency, on the Wednesday after, less a fee of 2.9% and 30 cents for each; the
 * week now, and a week whose Wednesday has not come, are still on their way. Each charge a payout carried
 * is named by the sample company's id for it, made from the payment's id. It runs only where the registry lists the
 * development payment plugin with its record, which the chapter of cards gives it on a developer's
 * machine. A payout written already is left as it is, so a later load adds only the weeks paid out since.
 */
final class PayoutSamples implements SampleChapter
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /** The part of each payment the sample company keeps, in hundredths of a percent. */
    private const int FEE_BASIS_POINTS = 290;

    /** What the sample company keeps of each payment besides, in cents. */
    private const int FEE_FIXED = 30;

    /** How many days after a week's Monday it is paid out: the Wednesday after. */
    private const int PAID_OUT_AFTER_DAYS = 9;

    /** What the load's line says it did. */
    private string $did = 'payouts: none, since the development payment plugin is not on this machine';

    /**
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  LedgerReader  $ledger  The payments the set took.
     * @param  Payouts  $payouts  Writes each payout once.
     * @param  ClockInterface  $clock  The real now.
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly LedgerReader $ledger,
        private readonly Payouts $payouts,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'payouts';
    }

    /**
     * What it holds, and what it did.
     */
    #[\Override]
    public function words(): string
    {
        return $this->did;
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Pay out each whole week of the payments taken through a plugin whose Wednesday has come, at the
     * real now, after the payments and the cards are made.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $pluginKey = $this->pluginKey();
        if ($pluginKey === null) {
            return 0;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $made = 0;
        foreach ($this->weeks() as $week => $payments) {
            $monday = substr($week, 4);
            $paidOutAt = (new \DateTimeImmutable($monday.' 09:00:00', new \DateTimeZone('UTC')))->modify('+'.self::PAID_OUT_AFTER_DAYS.' days');
            if ($paidOutAt > $now) {
                continue;
            }
            if ($this->payouts->record($pluginKey, $this->settlement($monday, $paidOutAt, $payments)) !== null) {
                $made++;
            }
        }
        $this->did = 'payouts of the development payment plugin, a week at a time, for the payments taken through a plugin';

        return $made;
    }

    /**
     * The development payment plugin's row key; null where it is not on this machine or has no record.
     */
    private function pluginKey(): ?int
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability === Capability::PaymentInterface && $plugin->manifest->name === self::PLUGIN) {
                return $plugin->recordId;
            }
        }

        return null;
    }

    /**
     * The payments the set took through a plugin, by their currency and the Monday, in UTC, of the week
     * each was received.
     *
     * @return array<string, list<Payment>> By the currency, a space and the Monday, `Y-m-d`.
     */
    private function weeks(): array
    {
        $weeks = [];
        $payments = AreaSamples::every(fn (PageRequest $page): mixed => $this->ledger->payments(null, $page));
        foreach ($payments as $payment) {
            if ($payment->method !== LedgerPaymentMethod::Plugin) {
                continue;
            }
            $received = new \DateTimeImmutable($payment->received_on, new \DateTimeZone('UTC'));
            $weeks[$payment->currency.' '.$received->modify('monday this week')->format('Y-m-d')][] = $payment;
        }
        ksort($weeks);
        foreach ($weeks as $week => $inWeek) {
            usort($inWeek, static fn (Payment $one, Payment $other): int => $one->id <=> $other->id);
            $weeks[$week] = $inWeek;
        }

        return $weeks;
    }

    /**
     * The payout of one week's payments.
     *
     * @param  string  $monday  The week's Monday, `Y-m-d`.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  list<Payment>  $payments  The week's payments, in one currency.
     */
    private function settlement(string $monday, \DateTimeImmutable $paidOutAt, array $payments): PaymentSettlement
    {
        $gross = 0;
        $fees = 0;
        foreach ($payments as $payment) {
            $gross += $payment->amount;
            $fees += intdiv($payment->amount * self::FEE_BASIS_POINTS + 5_000, 10_000) + self::FEE_FIXED;
        }
        $currency = $payments[0]->currency;

        return new PaymentSettlement(
            'sample-payout-'.$currency.'-'.$monday,
            $paidOutAt,
            new Money($gross, $currency),
            new Money($fees, $currency),
            new Money($gross - $fees, $currency),
            array_map(static fn (Payment $payment): string => 'sample-charge-'.$payment->public_id, $payments),
        );
    }
}
