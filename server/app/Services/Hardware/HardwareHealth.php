<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\Hooks\BuildingHttp;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\WorkingTable;
use App\Models\Hardware\Hardware;
use App\Services\Audit\WorkingStore;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\Hooks\CheckedBuildingHttp;
use App\Services\Hooks\HardwareSubscriptions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\HealthReport;
use App\Support\Hardware\ReportedFault;
use App\Support\Hardware\Showing;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The one writer and reader of what each piece of hardware last reported of its health (HW-15, HW-7): its
 * faults, what it shows and where it takes hooks.
 *
 * A piece reports with its own key, and a report replaces the last one whole, in a working table with no
 * audit entry. The text is the hardware's own, kept and shown as text, never as markup, and held to the
 * check for card numbers before any of it is kept: a part or a text that could hold one is kept as a
 * withheld mark in its place, so the fault still shows and the number is written nowhere, and what the piece
 * shows is left out where its address could hold one. Nothing of a report is logged. The port a piece
 * reports places its hooks at the address its call came from straight, never an address it reports, so a
 * key's hooks go only to where that key called from; an address the server may not call refuses the report
 * whole, with nothing kept, and a changed address is written to the piece's subscription with the key as its
 * actor and is not announced.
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
     * @param  BuildingHttp  $building  Whether a piece's address may be called.
     * @param  HardwareSubscriptions  $subscriptions  Where a piece's hooks go.
     */
    public function __construct(
        private WorkingStore $working,
        private HardwareService $hardware,
        private IntegrationKeyService $keys,
        private HardwareReleaseOrders $orders,
        private ClockInterface $clock,
        private BuildingHttp $building,
        private HardwareSubscriptions $subscriptions,
    ) {}

    /**
     * Replace the last report of the piece the calling key is tied to. A fault of the update is also kept with
     * the piece's order to run a release while one stands.
     *
     * @param  list<ReportedFault>  $faults  Every fault it has now, in the order sent; none where it is well.
     * @param  ?int  $hookPort  The port it takes hooks on; null for none.
     * @param  ?string  $from  The address the call came from straight; null where it came through the connector or carried by a frontend.
     * @param  ?Showing  $showing  What it shows now; null where it said nothing.
     * @return ?Refusal Null once it is kept; a refusal with code `noCredential` for a call that brought no
     *                  working key, `notFound` for a key tied to no piece of hardware, `invalidArgument` for a
     *                  port from a piece that is a browser, and `addressRefused` for a port at an address
     *                  that may not be called.
     */
    public function report(Caller $caller, array $faults, ?int $hookPort = null, ?string $from = null, ?Showing $showing = null): ?Refusal
    {
        $key = $caller->integrationKeyId === null ? null : $this->keys->find($caller->integrationKeyId->value);
        if ($key === null) {
            return StandardRefusals::noCredential();
        }
        $piece = $this->hardware->ofKey($key);
        if ($piece === null || $piece->retired_at !== null) {
            return StandardRefusals::notFound();
        }
        $address = null;
        if ($hookPort !== null) {
            if ($piece->typeOf()->isPointedAtSession()) {
                return new Refusal(RefusalCode::InvalidArgument, 'Hardware that is a browser takes no hooks.', 'hookPort is sent by hardware that listens, never by a check-in tablet (HW-7).', ['hookPort' => 'Hardware that is a browser takes no hooks.']);
            }
            $address = $from === null ? null : CheckedBuildingHttp::urlOf($from, $hookPort);
            $checked = $address === null ? null : $this->building->check($address);
            if ($checked !== true) {
                return $checked ?? new Refusal(RefusalCode::AddressRefused, 'The server may not call this address.', 'The report did not come straight from the building, so it has no address to call (SEC-65).', ['hookPort' => 'The server may not call this hardware at the address its call came from.']);
            }
        }
        $this->subscriptions->placed($piece, $address);
        $kept = array_map(self::withoutCardNumbers(...), $faults);
        $shown = $showing === null || PaymentCardDigits::otherText()->holds($showing->url) ? null : $showing;
        $row = [
            'hardware_id' => $piece->id,
            'faults' => json_encode(array_map(static fn (ReportedFault $fault): array => ['code' => $fault->code, 'part' => $fault->part, 'text' => $fault->text], $kept), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'reported_at' => CarbonImmutable::instance($this->clock->now()),
            'showing_url' => $shown?->url,
            'showing_since' => $shown === null ? null : CarbonImmutable::instance($shown->since),
        ];
        $this->working->write(WorkingTable::HardwareHealth, static fn (Builder $table): int => $table->upsert($row, ['hardware_id'], ['faults', 'reported_at', 'showing_url', 'showing_since']));
        if ($piece->release_id !== null) {
            $this->orders->keepFault($piece, $kept);
        }

        return null;
    }

    /**
     * The last report of each piece, read in one statement, by the piece's row key; a piece that never
     * reported is left out.
     *
     * @param  list<Hardware>  $hardware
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
        $rows = $this->working->table(WorkingTable::HardwareHealth)->whereIn('hardware_id', array_map(static fn (Hardware $piece): int => $piece->id, $hardware))->get(['hardware_id', 'faults', 'reported_at', 'showing_url', 'showing_since']);
        foreach ($rows as $row) {
            $faults = [];
            foreach ((array) json_decode((string) $row->faults, true, 4, JSON_THROW_ON_ERROR) as $fault) {
                $fault = (array) $fault;
                $faults[] = new ReportedFault((string) $fault['code'], (string) $fault['part'], (string) $fault['text']);
            }
            $showing = $row->showing_url === null ? null : new Showing((string) $row->showing_url, CarbonImmutable::parse((string) $row->showing_since)->utc());
            $reports[(int) $row->hardware_id] = new HealthReport($faults, CarbonImmutable::parse((string) $row->reported_at)->utc(), $showing);
        }

        return $reports;
    }

    /** A fault as it is kept: its part and its text each withheld where it could hold a card number. */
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
