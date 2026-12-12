<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Services\Hardware\HardwareChanges;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\ReportedFault;
use App\Support\HardwareReleases\ReleaseOrder;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\HardwareReleases\ReleaseVersionInPath;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The orders that tell a piece of hardware to run a release (docs/design.md HW-15, INT-14): making one,
 * finding the one a piece's own key may read, and keeping with it the last fault of the update the piece
 * reports while it stands.
 *
 * An order is kept on the piece: the release, when, who made it, a person or an integration key alike, and
 * the version it goes back from, worked out once as it is made from the version the piece last stated
 * ({@see backFrom()}), so nothing a piece sends later chooses what is signed. It is written
 * through the audit path, its `backFrom` with it. Whether it stands is {@see ReleaseOrder}'s one rule.
 *
 * Locks are taken in the one order every change of a release and its orders takes: the piece first, as the
 * version check of a save locks the record its path names before the operation runs, and then the release.
 * Removing a release locks the pieces of its type before the release ({@see HardwareReleases::remove()}).
 */
final readonly class HardwareReleaseOrders
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction an order is made in. Its default connection is asked at each call.
     * @param  HardwareService  $hardware  What each piece last stated, and the piece a key is tied to.
     * @param  IntegrationKeyService  $keys  The key a piece reads with.
     * @param  KeyColumns  $keyColumns  The columns that say who ordered.
     * @param  ClockInterface  $clock  The moment an order is made, and against which it stands.
     * @param  HardwareChanges  $changes  Tells a piece of its new order (HW-7).
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private HardwareService $hardware,
        private IntegrationKeyService $keys,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
        private HardwareChanges $changes,
    ) {}

    /**
     * Order a piece to run a release of its type, an earlier one included, in place of any order it kept.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  string  $releaseId  The release's public id, as the body named it.
     * @param  ?string  $shownVersion  The version the piece stated when the order's form was drawn; null where it stated none.
     * @param  ActedBy  $by  Who orders it: a person, or an integration key.
     * @return Hardware|Refusal The piece as it now stands; a refusal with code `notFound` for a piece retired
     *                          or gone by the time it is locked, `unknownReference` for a release not on file
     *                          or of another type, or `changedSinceRead` where the piece now states another
     *                          version than the form showed.
     */
    public function order(Hardware $hardware, string $releaseId, ?string $shownVersion, ActedBy $by): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $releaseId, $shownVersion, $by): Hardware|Refusal {
            $piece = Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();
            if ($piece === null || $piece->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            // Held until the order is written, so a removal of the release waits for it, or it for the removal.
            $release = HardwareRelease::query()->where('public_id', $releaseId)->sharedLock()->first();
            if ($release === null || $release->hardware_type !== $piece->type) {
                return new Refusal(RefusalCode::UnknownReference, 'That release is not on file for this type of hardware.', 'releaseId names no release of the hardware\'s type.', ['releaseId' => 'No such release.']);
            }
            $stated = $this->statedBy($piece);
            if ($stated !== $shownVersion) {
                return new Refusal(RefusalCode::ChangedSinceRead, 'This hardware\'s version changed since you opened it. Open it again and order the update there.', 'The version the hardware states is not softwareVersion as sent, so nothing was ordered. Read the hardware again, and send its version as it now states it.');
            }
            $piece->fill([
                'release_id' => $release->id,
                'release_ordered_at' => CarbonImmutable::instance($this->clock->now()),
                ...$this->keyColumns->columns($by, 'hardware', 'release_ordered'),
                'release_back_from' => $this->backFrom($stated, $release),
                'release_fault' => null,
            ]);
            $fields = HardwareChanges::fieldsOf($piece->getDirty());
            $piece->save();
            $this->changes->announce($piece, $fields);

            return $piece;
        });
    }

    /**
     * Keep with the piece's order the last fault of its update it reports, where {@see ReleaseOrder::faultToKeep()}
     * says to, written through the audit path. The piece is locked first, as an order and a release's removal
     * lock it, so a fault never lands on an order made or ended since the report was read.
     *
     * @param  Hardware  $hardware  The piece that reports.
     * @param  list<ReportedFault>  $faults  The faults it reports, checked for card numbers already.
     */
    public function keepFault(Hardware $hardware, array $faults): void
    {
        $this->connections->connection()->transaction(function () use ($hardware, $faults): void {
            $piece = Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();
            $release = $piece?->release_id === null ? null : HardwareRelease::query()->whereKey($piece->release_id)->first();
            if ($piece === null || $release === null) {
                return;
            }
            $text = ReleaseOrder::faultToKeep($piece, $release, $this->statedBy($piece), $this->clock->now(), $faults);
            if ($text !== null) {
                $piece->fill(['release_fault' => $text]);
                $piece->save();
            }
        });
    }

    /**
     * The piece a call's own key stands for, and the release it is ordered to run, where the order stands
     * now and the version is that release's, exactly as it was uploaded. Every other case is answered alike,
     * as not found: a key tied to no piece, another piece's release, another version, an order that ended
     * and a release deleted. A retired piece's key is revoked as it is retired, so a call with it, as with
     * any revoked key, is refused as one that brought no key, at the step that identifies the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ReleaseVersionInPath  $version  The version the path names.
     * @return array{0: Hardware, 1: HardwareRelease}|Refusal A refusal with code `noCredential` for a call that
     *                                                        brought no working key, and `notFound` for any
     *                                                        other case above.
     */
    public function standingFor(Caller $caller, ReleaseVersionInPath $version): array|Refusal
    {
        $key = $caller->integrationKeyId === null ? null : $this->keys->find($caller->integrationKeyId->value);
        if ($key === null) {
            return StandardRefusals::noCredential();
        }
        $piece = $this->hardware->ofKey($key);
        $release = $piece?->release_id === null ? null : HardwareRelease::query()->whereKey($piece->release_id)->first();
        $stated = $piece === null ? null : $this->statedBy($piece);
        if ($piece === null || $release === null || $release->version !== $version->version || ! ReleaseOrder::stands($piece, $release, $stated, $this->clock->now())) {
            return StandardRefusals::notFound();
        }

        return [$piece, $release];
    }

    /**
     * The release each piece's order names, by the release's row key, read in one statement.
     *
     * @param  list<Hardware>  $hardware  The pieces.
     * @return array<int, HardwareRelease>
     */
    public function releasesOf(array $hardware): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Hardware $piece): ?int => $piece->release_id, $hardware), static fn (?int $id): bool => $id !== null)));
        $releases = [];
        foreach ($ids === [] ? [] : HardwareRelease::query()->whereKey($ids)->get() as $release) {
            $releases[$release->id] = $release;
        }

        return $releases;
    }

    /**
     * The version an order goes back from, the one place it is decided: the version the piece last stated,
     * where it is numbered and higher than the release's ({@see ReleaseVersion::backFrom()}), and a release
     * of the same type is on file at it, by the hardware's ordering; otherwise none. So a piece that states a
     * version no release on file has is never sent back from it: its order stands with nothing to go back
     * from, the piece refuses the lower version, and the order ends not taken.
     *
     * @param  ?string  $stated  The version the piece last stated; null where it stated none.
     * @param  HardwareRelease  $release  The release ordered.
     */
    private function backFrom(?string $stated, HardwareRelease $release): ?string
    {
        $higher = ReleaseVersion::backFrom($stated, $release->version);
        if ($higher === null) {
            return null;
        }
        $onFile = HardwareRelease::query()->where('hardware_type', $release->hardware_type)->where('comparable_version', ReleaseVersion::comparable($higher))->exists();

        return $onFile ? $higher : null;
    }

    /**
     * The version a piece last stated, through its working key or else its newest; null for none.
     *
     * @param  Hardware  $piece  The piece.
     */
    private function statedBy(Hardware $piece): ?string
    {
        return $this->hardware->getDetails([$piece])[$piece->id]->seen?->clientVersion;
    }
}
