<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Hardware\Hardware as HardwareAnswer;
use App\Http\Resources\Hardware\HardwareKeySummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Queues\NamesShown;
use App\Support\Api\Caller;
use App\Support\Areas\AreaChain;
use Illuminate\Database\Eloquent\Collection;
use Psr\Clock\ClockInterface;

/**
 * The answers for hardware (docs/design.md D38, INT-14, SEC-10, R129): the one place a piece's answer is
 * put together for a caller, each fact read once for all the pieces of an answer, so a page of them costs
 * the same few statements as one, its location and the areas above it among them, however deep they sit. What its keys say of it is {@see HardwareService::factsOf()}'s.
 *
 * The class a check-in tablet reaches now is worked out at each answer ({@see PointedEvents}), and costs
 * no statement for a page of pieces none of which is pointed at one.
 *
 * Two fields name another record, and each is given only to a caller who may be given that record,
 * and is otherwise null, as for none: its key, to a caller who may see integration keys, and who added
 * it, to a caller who may see that piece of hardware and that person's name, whole or not at all. So the hardware
 * reading itself is given neither.
 */
final readonly class HardwareAnswers
{
    /**
     * @param  HardwareService  $hardware  What its keys say of each piece.
     * @param  PermissionAnswer  $permissions  Whether the caller may see keys, and hardware.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  ClockInterface  $clock  The moment of the answer, against which a demonstration lasts.
     * @param  IntegrationKeyService  $keys  The integration key that added a piece, where a key did.
     * @param  PointedEvents  $pointed  The event each check-in tablet reaches now.
     * @param  EventRules  $rules  The title of each event a tablet reaches.
     */
    public function __construct(
        private HardwareService $hardware,
        private PermissionAnswer $permissions,
        private NamesShown $names,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private PointedEvents $pointed,
        private EventRules $rules,
    ) {}

    /**
     * The answer for one piece.
     *
     * @param  Hardware  $hardware  The piece, saved.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Hardware $hardware, Caller $caller): HardwareAnswer
    {
        return $this->of([$hardware], $caller)[0];
    }

    /**
     * The answers for some pieces, in their order.
     *
     * @param  list<Hardware>  $hardware  The pieces, saved.
     * @param  Caller  $caller  Who is asking.
     * @return list<HardwareAnswer>
     */
    public function of(array $hardware, Caller $caller): array
    {
        $facts = $this->hardware->factsOf($hardware);
        (new Collection($hardware))->load(['tool.area', 'area']);
        $starts = [];
        foreach ($hardware as $piece) {
            $start = $piece->limitArea();
            if ($start !== null) {
                $starts[] = $start;
            }
        }
        $above = Area::above($starts);
        $chains = [];
        foreach ($hardware as $piece) {
            $start = $piece->limitArea();
            $chains[$piece->id] = $start === null ? new AreaChain([]) : AreaChain::of($start, $above);
            if ($start !== null) {
                $piece->knowChain($chains[$piece->id]);
            }
        }
        $seesKeys = $this->permissions->holdsForEveryRecord($caller, Permission::SystemIntegrationKeyView) === true;
        $seesAll = $this->permissions->holdsForEveryRecord($caller, Permission::AccessHardwareView) === true;
        $seesAdder = [];
        foreach ($hardware as $piece) {
            $seesAdder[$piece->id] = $seesAll || $this->permissions->forRecord($caller, Permission::AccessHardwareView, $piece) === true;
        }
        $adders = [];
        $ids = array_values(array_unique(array_filter(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->added_by_person_id : null, $hardware), static fn (?int $id): bool => $id !== null)));
        foreach ($ids === [] ? [] : Person::query()->whereKey($ids)->get() as $person) {
            $adders[$person->id] = $person;
        }
        $keyIds = $this->keys->publicIdsOf(array_map(static fn (Hardware $piece): ?int => $seesAdder[$piece->id] ? $piece->added_by_integration_key_id : null, $hardware));
        $shown = $this->names->for($caller);
        $reached = $this->pointed->reachedBy($hardware);
        $events = [];
        foreach ($reached as $event) {
            $events[$event->id] = $event;
        }
        $rules = $events === [] ? [] : $this->rules->of(array_values($events));
        $now = $this->clock->now();
        $answers = [];
        foreach ($hardware as $piece) {
            $pieceFacts = $facts[$piece->id];
            $adder = $piece->added_by_person_id === null || ! $seesAdder[$piece->id] ? null : $adders[$piece->added_by_person_id] ?? null;
            $answers[] = HardwareAnswer::of(
                $piece,
                $chains[$piece->id],
                $pieceFacts,
                $seesKeys && $pieceFacts->workingKey !== null ? HardwareKeySummary::of($pieceFacts->workingKey) : null,
                $adder !== null && $shown($adder) ? PersonSummary::of($adder) : null,
                $now,
                $piece->added_by_integration_key_id === null || ! $seesAdder[$piece->id] ? null : ($keyIds[$piece->added_by_integration_key_id] ?? null),
                $reached[$piece->id] ?? null,
                isset($reached[$piece->id]) ? $rules[$reached[$piece->id]->id]->title : '',
            );
        }

        return $answers;
    }
}
