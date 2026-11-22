<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\WorkingTable;
use App\Models\Hardware\Hardware;
use App\Services\Audit\WorkingStore;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HealthReport;
use App\Support\Hardware\ReportedFault;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * What each piece of hardware last reported of its health (docs/design.md HW-15, R520): its faults, each a
 * code, a part and one line of text, and when. A piece reports with its own key, and a report replaces the
 * last one whole, in a working table with no audit entry ({@see WorkingTable::HardwareHealth}).
 *
 * The text is the hardware's own: it is kept and shown as text, never as markup, and held to the check for
 * card numbers, in its reading for text that is not a payer's entry, before any of it is kept. A part or a
 * text that holds what could be a card number is kept as {@see WITHHELD_PART} or {@see WITHHELD_TEXT} in its
 * place, so the fault still shows and the number is written nowhere. A fault of the update is also kept with
 * the piece's order to run a release while it stands ({@see HardwareReleaseOrders::keepFault()}). Nothing of a
 * report is logged.
 */
final readonly class HardwareHealth
{
    /** The part kept in place of one that held what could be a card number. */
    public const string WITHHELD_PART = 'withheld';

    /** The text kept in place of one that held what could be a card number. */
    public const string WITHHELD_TEXT = 'The hardware\'s words for this fault were not kept, since they held what could be a card number.';

    /**
     * @param  WorkingStore  $working  The one way the working table is written.
     * @param  HardwareService  $hardware  The piece a key is tied to.
     * @param  IntegrationKeyService  $keys  The key that calls, by its id.
     * @param  HardwareReleaseOrders  $orders  Keeps a fault of the update with a standing order.
     * @param  ClockInterface  $clock  The moment of a report.
     */
    public function __construct(
        private WorkingStore $working,
        private HardwareService $hardware,
        private IntegrationKeyService $keys,
        private HardwareReleaseOrders $orders,
        private ClockInterface $clock,
    ) {}

    /**
     * Replace the last report of the piece the calling key is tied to.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<ReportedFault>  $faults  Every fault it has now, in the order sent; none where it is well.
     * @return ?Refusal Null once it is kept; a refusal with code `noCredential` for a call that brought no
     *                  working key, and `notFound` for a key tied to no piece of hardware.
     */
    public function report(Caller $caller, array $faults): ?Refusal
    {
        $key = $caller->integrationKeyId === null ? null : $this->keys->find($caller->integrationKeyId->value);
        if ($key === null) {
            return StandardRefusals::noCredential();
        }
        $piece = $this->hardware->ofKey($key);
        if ($piece === null || $piece->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        $kept = array_map(self::withoutCardNumbers(...), $faults);
        $row = [
            'hardware_id' => $piece->id,
            'faults' => json_encode(array_map(static fn (ReportedFault $fault): array => ['code' => $fault->code, 'part' => $fault->part, 'text' => $fault->text], $kept), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'reported_at' => CarbonImmutable::instance($this->clock->now()),
        ];
        $this->working->write(WorkingTable::HardwareHealth, static fn (Builder $table): int => $table->upsert($row, ['hardware_id'], ['faults', 'reported_at']));
        if ($piece->release_id !== null) {
            $this->orders->keepFault($piece, $kept);
        }

        return null;
    }

    /**
     * The last report of each piece, read in one statement, by the piece's row key; a piece that never
     * reported is left out.
     *
     * @param  list<Hardware>  $hardware  The pieces.
     * @return array<int, HealthReport>
     *
     * @throws \JsonException When a row holds what no report writes.
     */
    public function of(array $hardware): array
    {
        if ($hardware === []) {
            return [];
        }
        $reports = [];
        $rows = $this->working->table(WorkingTable::HardwareHealth)->whereIn('hardware_id', array_map(static fn (Hardware $piece): int => $piece->id, $hardware))->get(['hardware_id', 'faults', 'reported_at']);
        foreach ($rows as $row) {
            $faults = [];
            foreach ((array) json_decode((string) $row->faults, true, 4, JSON_THROW_ON_ERROR) as $fault) {
                $fault = (array) $fault;
                $faults[] = new ReportedFault((string) $fault['code'], (string) $fault['part'], (string) $fault['text']);
            }
            $reports[(int) $row->hardware_id] = new HealthReport($faults, CarbonImmutable::parse((string) $row->reported_at)->utc());
        }

        return $reports;
    }

    /**
     * A fault as it is kept: its part and its text, each in place of what held what could be a card number.
     *
     * @param  ReportedFault  $fault  The fault as reported.
     */
    private static function withoutCardNumbers(ReportedFault $fault): ReportedFault
    {
        $check = PaymentCardDigits::otherText();

        return new ReportedFault(
            $fault->code,
            $check->holds($fault->part) ? self::WITHHELD_PART : $fault->part,
            $check->holds($fault->text) ? self::WITHHELD_TEXT : $fault->text,
        );
    }
}
