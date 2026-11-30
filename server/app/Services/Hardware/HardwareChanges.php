<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Tools\Tool;
use App\Services\Hooks\HardwareSubscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * Announces that what a piece of hardware's own answer says changed, as `hardware.changed` (docs/design.md
 * HW-7), in the transaction of the change: the piece's id and the names of the answer's fields that
 * changed, and no fact. A write to a piece names the fields its changed columns stand behind
 * ({@see fieldsOf()}); a mark or a new name of a tool or an area names the pieces located there, or for a
 * mark beneath it too; a change of a piece's key names its key. A seen-stamp, a status going online or
 * offline, a delivery and a health report are never announced, and nothing here is called for them.
 *
 * A revoked key ends what it made possible in the same change (HW-6, HW-16): the piece's own subscription,
 * and an admin's unlock of the piece; and the last legacy piece's, plain HTTP for legacy hardware (SEC-68),
 * which the retire of the last legacy piece in use ends too ({@see retired()}).
 */
final readonly class HardwareChanges
{
    /** The answer's fields each column of a piece stands behind. */
    private const array FIELDS = [
        'name' => ['name'],
        'screen_layout' => ['screen'],
        'screen_values' => ['screen'],
        'credential_types' => ['credentialTypes'],
        'settings' => ['settings'],
        'demonstration_name' => ['demonstration', 'unlockedUntil'],
        'demonstration_ends_at' => ['demonstration', 'unlockedUntil'],
        'pointed_event_id' => ['pointedAt'],
        'pointed_at' => ['pointedAt'],
        'tool_id' => ['location', 'area', 'inService', 'outOfServiceReason', 'unlockedUntil'],
        'area_id' => ['location', 'area', 'inService', 'outOfServiceReason', 'unlockedUntil'],
        'release_id' => ['release', 'releaseNotTaken'],
        'release_ordered_at' => ['release', 'releaseNotTaken'],
        'unlock_ends_at' => ['unlock', 'unlockedUntil', 'cannotUnlockReason'],
        'retired_at' => ['state'],
    ];

    /** An area and every area beneath it, by row key, as SQL taking the area's row key. */
    private const string INSIDE_SQL = 'WITH RECURSIVE inside(id) AS (SELECT id FROM areas WHERE id = ? UNION SELECT a.id FROM areas a JOIN inside ON a.parent_id = inside.id) SELECT id FROM inside';

    /**
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  HardwareSubscriptions  $subscriptions  Removes the subscription of a piece whose key is revoked.
     * @param  ClockInterface  $clock  The moment an unlock is ended at.
     * @param  LegacyHardware  $legacy  Turns plain HTTP off when the last legacy piece's key is revoked.
     */
    public function __construct(
        private HookAnnouncer $hooks,
        private HardwareSubscriptions $subscriptions,
        private ClockInterface $clock,
        private LegacyHardware $legacy,
    ) {}

    /**
     * Announce a piece's change, by the fields named; none named announces nothing.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  list<string>  $fields  The answer's names of the fields that changed.
     */
    public function announce(Hardware $hardware, array $fields): void
    {
        $fields = array_values(array_unique($fields));
        if ($fields === []) {
            return;
        }
        $this->hooks->announce(HookName::HardwareChanged, ['hardwareId' => $hardware->public_id], $fields);
    }

    /**
     * The answer's fields that a piece's changed columns stand behind, each once.
     *
     * @param  array<string, mixed>  $dirty  The columns changed, as the model gives them.
     * @return list<string>
     */
    public static function fieldsOf(array $dirty): array
    {
        $fields = [];
        foreach (array_keys($dirty) as $column) {
            foreach (self::FIELDS[$column] ?? [] as $field) {
                $fields[$field] = true;
            }
        }

        return array_keys($fields);
    }

    /**
     * Announce each piece that is not retired located at a tool or an area, and for an area at every area
     * and tool beneath it where asked.
     *
     * @param  Tool|Area  $place  The tool or the area.
     * @param  bool  $beneath  Whether the pieces beneath an area are announced too, as for a mark.
     * @param  list<string>  $fields  The answer's names of the fields that changed.
     */
    public function announceAt(Tool|Area $place, bool $beneath, array $fields): void
    {
        $query = Hardware::query()->whereNull('retired_at');
        if ($place instanceof Tool) {
            $query->where('tool_id', $place->id);
        } elseif (! $beneath) {
            $query->where('area_id', $place->id);
        } else {
            $inside = self::INSIDE_SQL;
            $query->where(static function (Builder $there) use ($inside, $place): void {
                $there->whereRaw("area_id IN ({$inside})", [$place->id])->orWhereRaw("tool_id IN (SELECT tools.id FROM tools WHERE tools.area_id IN ({$inside}))", [$place->id]);
            });
        }
        foreach ($query->orderBy('id')->get() as $piece) {
            $this->announce($piece, $fields);
        }
    }

    /**
     * Announce each piece that is not retired located at some tools and areas, by their row keys.
     *
     * @param  list<int>  $areaKeys  The areas.
     * @param  list<int>  $toolKeys  The tools.
     * @param  list<string>  $fields  The answer's names of the fields that changed.
     */
    public function announceAtPlaces(array $areaKeys, array $toolKeys, array $fields): void
    {
        if ($areaKeys === [] && $toolKeys === []) {
            return;
        }
        $pieces = Hardware::query()->whereNull('retired_at')->where(static function (Builder $there) use ($areaKeys, $toolKeys): void {
            $there->whereIn('area_id', $areaKeys)->orWhereIn('tool_id', $toolKeys);
        })->orderBy('id')->get();
        foreach ($pieces as $piece) {
            $this->announce($piece, $fields);
        }
    }

    /**
     * A key tied to a piece changed what the piece's answer says of it: its pace or its text.
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    public function keyChanged(int $hardwareKey): void
    {
        $piece = Hardware::query()->whereKey($hardwareKey)->first();
        if ($piece !== null) {
            $this->announce($piece, ['key']);
        }
    }

    /**
     * A key tied to a piece was revoked: the piece's subscription is removed, an admin's unlock of it ends,
     * and the change is announced; where it leaves no legacy hardware, plain HTTP for it is turned off
     * (SEC-68), last, after the piece's row. The caller is inside the revoke's transaction, with its actor set.
     *
     * @param  int  $hardwareKey  The piece's row key.
     */
    public function keyRevoked(int $hardwareKey): void
    {
        $this->subscriptions->ended($hardwareKey);
        $piece = Hardware::query()->whereKey($hardwareKey)->lockForUpdate()->first();
        if ($piece === null) {
            return;
        }
        $piece->endUnlock(CarbonImmutable::instance($this->clock->now()));
        $fields = ['key', 'state', 'cannotUnlockReason', ...self::fieldsOf($piece->getDirty())];
        if ($piece->isDirty()) {
            $piece->save();
        }
        $this->announce($piece, $fields);
        $this->legacy->keyRevoked($piece);
    }

    /**
     * Turn plain HTTP for legacy hardware off where the piece just retired was the last of it in use
     * (SEC-68). The caller is inside the retire's transaction, with its actor set, and has saved the piece
     * retired.
     *
     * @param  Hardware  $piece  The piece retired.
     */
    public function retired(Hardware $piece): void
    {
        $this->legacy->pieceRetired($piece);
    }
}
