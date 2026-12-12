<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\PaymentReports\PaymentReportsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The reports a payment company sent that matched no charge yet (docs/design.md INT-16; working state,
 * D154): each kept in the system's own terms and never the call's body, once, by a fingerprint of what it
 * says, until it is matched or it is older than the setting's age ({@see PaymentReportsSettings::KEPT_SECONDS}),
 * when it is let go. A report of a saved method is never kept: it names the method by its token.
 */
final readonly class KeptPaymentReports
{
    /** How many kept reports are read at a time, as a run walks them all. */
    public const int BATCH = 500;

    /**
     * @param  WorkingStore  $store  Writes the working table.
     * @param  ClockInterface  $clock  When each is kept.
     * @param  SettingsReader  $settings  How long one is kept.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * Keep a report of a charge, a refund or a dispute; one kept already is kept once.
     *
     * @param  InstalledPlugin  $plugin  Its plugin, with a record.
     * @param  PaymentReport  $report  The report.
     *
     * @throws \LogicException For a report of a saved method, which is never kept.
     */
    public function keep(InstalledPlugin $plugin, PaymentReport $report): void
    {
        if (! in_array($report->type, [PaymentReportType::Charge, PaymentReportType::Refund, PaymentReportType::Dispute], true)) {
            throw new \LogicException('A report of a saved method names it by its token, and is never kept.');
        }
        $row = [
            'fingerprint' => self::fingerprint($plugin, $report),
            'plugin_id' => $plugin->recordId,
            'type' => $report->type->value,
            'provider_reference' => $report->providerReference,
            'reference' => $report->referenceId,
            'charge_provider_reference' => $report->chargeProviderReference,
            'outcome' => $report->outcome?->value,
            'failure_reason' => $report->failureReason?->value,
            'amount' => $report->amount?->amount,
            'currency' => $report->amount?->currency,
            'dispute_status' => $report->disputeStatus?->value,
            'happened_at' => $report->at->format('Y-m-d H:i:s.uP'),
            'kept_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
        ];
        $this->store->write(WorkingTable::UnmatchedPaymentReports, static fn (Builder $table): int => $table->insertOrIgnore($row));
    }

    /**
     * The next reports kept, oldest first, each with the row key of its plugin's record: a run walks the
     * whole table by these, so a report behind many that never match is still taken again.
     *
     * @param  int  $afterKey  The row key to start after; 0 for the first.
     * @return list<array{id: int, pluginKey: int, report: PaymentReport}>
     */
    public function after(int $afterKey): array
    {
        $kept = [];
        foreach ($this->store->table(WorkingTable::UnmatchedPaymentReports)->where('id', '>', $afterKey)->orderBy('id')->limit(self::BATCH)->get() as $row) {
            $amount = $row->amount === null ? null : new Money((int) $row->amount, (string) $row->currency);
            $kept[] = ['id' => (int) $row->id, 'pluginKey' => (int) $row->plugin_id, 'report' => new PaymentReport(
                PaymentReportType::from((string) $row->type),
                (string) $row->provider_reference,
                new \DateTimeImmutable((string) $row->happened_at),
                $row->reference === null ? null : (string) $row->reference,
                $row->charge_provider_reference === null ? null : (string) $row->charge_provider_reference,
                $row->outcome === null ? null : PaymentStatus::from((string) $row->outcome),
                $row->failure_reason === null ? null : PaymentFailureReason::from((string) $row->failure_reason),
                $amount,
                null,
                $row->dispute_status === null ? null : PaymentDisputeState::from((string) $row->dispute_status),
            )];
        }

        return $kept;
    }

    /**
     * Let go of every report kept longer than the setting's age: its charge was never recorded here, so an
     * admin finds it at the payment company, and it is not tried again for ever.
     *
     * @return int How many were let go.
     */
    public function letGoOfOld(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->subSeconds($this->settings->integer(PaymentReportsSettings::KEPT_SECONDS))->format('Y-m-d H:i:s.uP');

        return $this->store->write(WorkingTable::UnmatchedPaymentReports, static fn (Builder $table): int => $table->where('kept_at', '<', $before)->delete());
    }

    /**
     * How many reports are kept now.
     */
    public function count(): int
    {
        return $this->store->table(WorkingTable::UnmatchedPaymentReports)->count();
    }

    /**
     * Forget a report once it is matched.
     *
     * @param  int  $id  Its row key.
     */
    public function forget(int $id): void
    {
        $this->store->write(WorkingTable::UnmatchedPaymentReports, static fn (Builder $table): int => $table->where('id', $id)->delete());
    }

    /**
     * The fingerprint of what a report says, so the same report kept twice is one row.
     *
     * @param  InstalledPlugin  $plugin  Its plugin.
     * @param  PaymentReport  $report  The report.
     *
     * @throws \JsonException Never: a report's values are always written.
     */
    private static function fingerprint(InstalledPlugin $plugin, PaymentReport $report): string
    {
        return hash('sha256', $plugin->recordId.'|'.json_encode($report, JSON_THROW_ON_ERROR));
    }
}
