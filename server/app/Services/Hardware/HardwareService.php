<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Hardware\CannotUnlockReason;
use App\Enums\Hardware\HardwareState;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\ToolSessions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\KeyHealth;
use App\Services\Places\PlaceAnswers;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\Demonstration;
use App\Support\Hardware\HardwareFacts;
use App\Support\Hardware\HardwareSettingValues;
use App\Support\Hardware\Screen;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The hardware (docs/design.md D38, HW-3, R519, R576, INT-14): the one place a piece is added, changed,
 * located and retired, told what to show and put in a demonstration, found and listed, and where what
 * its keys say of it is worked out.
 *
 * A piece is located at one tool or one area, or nowhere (HW-5), and at most eight pieces that are not
 * retired are located at one; the place is locked by the caller before it is counted, so two acts at once
 * count in turn. Moving a piece changes its row and never its key.
 *
 * A piece is set up by making an integration key tied to it, as any key is made
 * ({@see IntegrationKeyService::makeTied()}), and holds one working key at a time; its key is changed,
 * replaced and revoked as any key is. Retiring is for hardware that is gone: its keys are revoked, and
 * nothing is done with it any more but reading it. Retiring, moving a piece and taking it from its place
 * each end, as stopped, the open tool session the piece's key opened, in the act's own transaction, since
 * a reader whose key no longer works cannot end it itself. Every act reads the piece again under a lock
 * inside its transaction and decides from that copy, and writes nothing where nothing changes, so one
 * change is one audit entry under whoever made it.
 *
 * Where a piece stands is worked out from its record and its keys and is never stored, by the first that
 * fits: retired; not set up where no key was ever tied to it; revoked where it had keys and none works;
 * offline where its working key has a pace and was last seen, or made where never seen, longer ago than
 * that pace and the ten seconds a stamp may lag the call it records ({@see KeyHealth}); and otherwise
 * online.
 */
final readonly class HardwareService
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** A key of the hardware row that works now, as SQL over `hardware`, taking the moment twice over. */
    private const string WORKING_KEY_SQL = 'EXISTS (SELECT 1 FROM integration_keys WHERE integration_keys.hardware_id = hardware.id AND integration_keys.revoked_at IS NULL AND (integration_keys.expires_at IS NULL OR integration_keys.expires_at > ?::timestamptz))';

    /** The area the hardware row belongs to, as SQL over `hardware`: the area it is located at, or its tool's area; null where it is located nowhere. */
    private const string AREA_SQL = '(CASE WHEN hardware.tool_id IS NOT NULL THEN (SELECT tools.area_id FROM tools WHERE tools.id = hardware.tool_id) ELSE hardware.area_id END)';

    /** Any key ever made for the hardware row, as SQL over `hardware`. */
    private const string ANY_KEY_SQL = 'EXISTS (SELECT 1 FROM integration_keys WHERE integration_keys.hardware_id = hardware.id)';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each act. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  IntegrationKeyService  $keys  Revokes the keys of a piece retired.
     * @param  KeyHealth  $health  When each key last called, and what it said of itself.
     * @param  SettingsReader  $settings  How long a demonstration lasts where no end is given.
     * @param  KeyColumns  $keyColumns  Writes who added a piece.
     * @param  CredentialTypesColumn  $credentialTypesColumn  Whether a piece keeps the types of credential it reads yet.
     * @param  ToolSessions  $sessions  Ends the open tool sessions of a piece's keys as it is moved or taken from its place.
     * @param  HardwareChanges  $changes  Announces each change of a piece that its own answer shows.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private SettingsReader $settings,
        private KeyColumns $keyColumns,
        private CredentialTypesColumn $credentialTypesColumn,
        private ToolSessions $sessions,
        private HardwareChanges $changes,
    ) {}

    /**
     * Add a piece of hardware, not set up yet, located where it is to be, or nowhere. The area it
     * belongs to follows from its location and is not kept apart (docs/design.md P6). The caller has its
     * actor set.
     *
     * @param  string  $name  What it is called, 1 to 100 characters.
     * @param  HardwareType  $type  Its type.
     * @param  ActedBy  $by  Who adds it: a person, or an integration key.
     * @param  Tool|Area|null  $location  Where it is located, of a type its type allows, not retired and locked; null for nowhere.
     * @param  ?list<AccessCredentialType>  $credentialTypes  The types of credential it reads, one or more;
     *                                                        null for its type's starting list.
     * @return Hardware|Refusal The piece, or a refusal with code `locationFull` where the location has as
     *                          much hardware as it may, or `unavailable` for types chosen while the
     *                          update that keeps them has not run.
     */
    public function add(string $name, HardwareType $type, ActedBy $by, Tool|Area|null $location = null, ?array $credentialTypes = null): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($name, $type, $by, $location, $credentialTypes): Hardware|Refusal {
            if ($credentialTypes !== null && ! $this->credentialTypesColumn->isThere()) {
                return self::credentialTypesPending();
            }
            if ($location !== null && $this->isFull($location)) {
                return self::locationFull();
            }
            $hardware = new Hardware([
                'name' => $name,
                'type' => $type->value,
                'added_for_area_id' => null,
                'tool_id' => $location instanceof Tool ? $location->id : null,
                'area_id' => $location instanceof Area ? $location->id : null,
                ...$this->keyColumns->columns($by, 'hardware', 'added'),
                'screen_layout' => null,
                'screen_values' => null,
                'demonstration_name' => null,
                'demonstration_ends_at' => null,
                'retired_at' => null,
            ]);
            $this->readsAtFirst($hardware, $type, $credentialTypes);
            $hardware->save();

            return $hardware;
        });
    }

    /**
     * Change what a piece is called. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  ?string  $name  Its new name; null to keep it.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked.
     */
    public function change(Hardware $hardware, ?string $name): Hardware|Refusal
    {
        return $this->act($hardware, function (Hardware $locked) use ($name): Hardware {
            if ($name !== null) {
                $locked->name = $name;
            }

            return $locked;
        });
    }

    /**
     * Retire a piece that is gone: its keys are revoked, and it is kept on record only. A piece already retired is left as it is. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one gone
     *                          by the time it is locked.
     */
    public function retire(Hardware $hardware): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware): Hardware|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            if ($locked->retired_at !== null) {
                return $locked;
            }
            $this->revokeKeysOf($locked);
            $locked->refresh();
            $locked->endUnlock($this->now());
            $locked->retired_at = $this->now();
            $fields = HardwareChanges::fieldsOf($locked->getDirty());
            $locked->save();
            $this->changes->announce($locked, $fields);
            $this->changes->retired($locked);

            return $locked;
        });
    }

    /**
     * Tell a piece what to show while it waits, in place of what it showed. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  Screen  $screen  What it is to show; nothing set clears it.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked.
     */
    public function setScreen(Hardware $hardware, Screen $screen): Hardware|Refusal
    {
        return $this->act($hardware, static function (Hardware $locked) use ($screen): Hardware {
            $locked->showOnScreen($screen);

            return $locked;
        });
    }

    /**
     * Set the types of credential a piece reads, in place of those it read (docs/design.md ACC-24): one or
     * more, kept each once in the order of their cases, so the same types in another order change nothing
     * and write nothing. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  list<AccessCredentialType>  $types  The types it is to read, one or more.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or `unavailable` while the
     *                          update that keeps the types has not run.
     *
     * @throws \InvalidArgumentException When no type is given.
     */
    public function setCredentialTypes(Hardware $hardware, array $types): Hardware|Refusal
    {
        if ($types === []) {
            throw new \InvalidArgumentException('A piece of hardware reads one type of credential at least.');
        }
        if (! $this->credentialTypesColumn->isThere()) {
            return self::credentialTypesPending();
        }

        return $this->act($hardware, static function (Hardware $locked) use ($types): Hardware {
            $locked->readCredentialTypes($types);

            return $locked;
        });
    }

    /**
     * Set a piece's settings, in place of those it had (docs/design.md HW-17): every name its type states,
     * a name left out at the value it starts from, so the same values change nothing and write nothing.
     * The caller has its actor set, and has checked the values against the type's list.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  array<array-key, mixed>  $values  The values sent, by name, checked.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or of a type that states no
     *                          settings.
     */
    public function setSettings(Hardware $hardware, array $values): Hardware|Refusal
    {
        return $this->act($hardware, static function (Hardware $locked) use ($values): Hardware|Refusal {
            $type = $locked->typeOf();
            if ($type->settings() === []) {
                return StandardRefusals::notFound();
            }
            $kept = HardwareSettingValues::kept($type, $values);
            if ($kept !== $locked->settingValues()) {
                $locked->keepSettings($kept);
            }

            return $locked;
        });
    }

    /**
     * Put a piece in a demonstration, in place of any it was in. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  string  $name  What it plays, of the shape a layout's name has.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends, later than now and at most a day ahead; null
     *                                       for as many minutes ahead as the setting says.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or of a type whose key does
     *                          not ask the access check, for which no demonstration is offered.
     *
     * @throws \InvalidArgumentException When the name is not of its shape.
     */
    public function setDemonstration(Hardware $hardware, string $name, ?\DateTimeImmutable $endsAt): Hardware|Refusal
    {
        $now = $this->now();
        $demonstration = new Demonstration($name, $endsAt ?? $now->addMinutes($this->settings->integer(IntegrationKeySettings::DEMONSTRATION_MINUTES))->toDateTimeImmutable());

        return $this->act($hardware, static function (Hardware $locked) use ($demonstration): Hardware|Refusal {
            if (! $locked->typeOf()->asksTheAccessCheck()) {
                return StandardRefusals::notFound();
            }
            $locked->demonstrate($demonstration);

            return $locked;
        });
    }

    /**
     * Take a piece out of any demonstration. One that has ended is none, so clearing it writes nothing.
     * The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked.
     */
    public function clearDemonstration(Hardware $hardware): Hardware|Refusal
    {
        $now = $this->now();

        return $this->act($hardware, static function (Hardware $locked) use ($now): Hardware {
            if ($locked->demonstrationAt($now) !== null) {
                $locked->demonstrate(null);
            }

            return $locked;
        });
    }

    /**
     * Locate a piece at a tool or an area, in place of where it was, never touching its key. Being there
     * already changes nothing. A move ends, as stopped, the open tool session the piece's key opened, since
     * a reader no longer at its tool cannot speak for it (ACC-9). The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  Tool|Area  $location  Where it goes, of a type its type allows, not retired and locked, so two
     *                               acts at once count in turn.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or `locationFull` where the
     *                          location has as much hardware as it may.
     */
    public function setLocation(Hardware $hardware, Tool|Area $location): Hardware|Refusal
    {
        return $this->act($hardware, function (Hardware $locked) use ($location): Hardware|Refusal {
            $toolId = $location instanceof Tool ? $location->id : null;
            $areaId = $location instanceof Area ? $location->id : null;
            if ($locked->tool_id === $toolId && $locked->area_id === $areaId) {
                return $locked;
            }
            if ($this->isFull($location)) {
                return self::locationFull();
            }
            $this->stopSessionsOf($locked);
            $locked->tool_id = $toolId;
            $locked->area_id = $areaId;
            // An unlock ends with the place that made it possible (HW-16).
            $locked->endUnlock($this->now());

            return $locked;
        });
    }

    /**
     * Locate a piece nowhere, never touching its key. A piece located nowhere is left as it is. A piece
     * taken from a tool ends, as stopped, the open tool session its key opened there (ACC-9). The caller
     * has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked.
     */
    public function clearLocation(Hardware $hardware): Hardware|Refusal
    {
        return $this->act($hardware, function (Hardware $locked): Hardware {
            if ($locked->tool_id !== null) {
                $this->stopSessionsOf($locked);
            }
            $locked->tool_id = null;
            $locked->area_id = null;
            $locked->endUnlock($this->now());

            return $locked;
        });
    }

    /**
     * Unlock a piece by hand for a set time, in place of any unlock of it that holds (HW-16): the door it is
     * located at stays open, or the tool stays switched on, for anyone until then. Refused, with words that
     * say why, for a piece that cannot be unlocked now ({@see CannotUnlockReason}); a type that holds no latch
     * is answered as not found, as for a demonstration. The caller has its actor set, and has asked that the
     * time is from a minute to the limit `doorUnlockMaxSeconds`.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  int  $seconds  For how long, in seconds.
     * @param  ActedBy  $by  Who unlocks it: a person, or an integration key.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or holds no latch, or
     *                          `cannotUnlock` with the reason's words.
     */
    public function unlock(Hardware $hardware, int $seconds, ActedBy $by): Hardware|Refusal
    {
        $now = $this->now();

        return $this->act($hardware, function (Hardware $locked) use ($seconds, $by, $now): Hardware|Refusal {
            $reason = $this->cannotUnlockReason($locked, $now);
            if ($reason === CannotUnlockReason::NoLatch) {
                return StandardRefusals::notFound();
            }
            if ($reason !== null) {
                return new Refusal(RefusalCode::CannotUnlock, $reason->words(), "The hardware's cannotUnlockReason is {$reason->value} (HW-16).");
            }
            $locked->fill([
                'unlock_ends_at' => $now->addSeconds($seconds),
                'unlock_started_at' => $now,
                ...$this->keyColumns->columns($by, 'hardware', 'unlock_started'),
            ]);

            return $locked;
        });
    }

    /**
     * End an admin's unlock of a piece now (HW-16), and nothing else: an event that holds its place unlocked
     * still does. A piece with no unlock that holds is left as it is. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one that
     *                          is retired, or gone, by the time it is locked, or holds no latch.
     */
    public function lock(Hardware $hardware): Hardware|Refusal
    {
        $now = $this->now();

        return $this->act($hardware, static function (Hardware $locked) use ($now): Hardware|Refusal {
            if (! $locked->typeOf()->asksTheAccessCheck()) {
                return StandardRefusals::notFound();
            }
            $locked->endUnlock($now);

            return $locked;
        });
    }

    /**
     * Why a piece cannot be unlocked by hand at a moment; null where it can (HW-16): the one place the
     * server works it out for an act, as the answer works it out for a screen.
     *
     * @param  Hardware  $hardware  The piece.
     * @param  CarbonImmutable  $now  The moment.
     */
    private function cannotUnlockReason(Hardware $hardware, CarbonImmutable $now): ?CannotUnlockReason
    {
        $place = $this->locationOf($hardware);
        $start = $hardware->limitArea();
        $inService = $place === null || $start === null ? $place === null || $place->inService() : $start->chain()->markAt($place) === null;
        $state = $this->factsOf([$hardware])[$hardware->id]->state;

        return CannotUnlockReason::of($hardware, $hardware->typeOf(), $state, $inService, $now);
    }

    /**
     * Announce a change a part made to a piece's record that its own answer shows (HW-7), as `hardware.changed`
     * naming the fields its changed columns stand behind. The caller is inside the change's transaction.
     *
     * @param  Hardware  $hardware  The piece, changed and not saved yet.
     */
    public function announceChange(Hardware $hardware): void
    {
        $this->changes->announce($hardware, HardwareChanges::fieldsOf($hardware->getDirty()));
    }

    /**
     * Where a piece is located; null for nowhere.
     *
     * @param  Hardware  $hardware  The piece.
     */
    public function locationOf(Hardware $hardware): Tool|Area|null
    {
        return match (true) {
            $hardware->tool_id !== null => $hardware->tool,
            $hardware->area_id !== null => $hardware->area,
            default => null,
        };
    }

    /**
     * A piece by its public id, retired or not.
     *
     * @param  string  $publicId  The id as a path gave it.
     */
    public function find(string $publicId): ?Hardware
    {
        return Hardware::query()->where('public_id', $publicId)->first();
    }

    /**
     * The hardware a key is tied to; null for a key tied to none. While the table's migration is
     * pending no key was made for any, so the server still answers.
     *
     * @param  IntegrationKey  $key  The key.
     */
    public function ofKey(IntegrationKey $key): ?Hardware
    {
        if ($key->hardware_id === null) {
            return null;
        }
        try {
            return Hardware::query()->whereKey($key->hardware_id)->first();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * The query of the list of hardware, by name and then by row key, so the order is total: the list's page
     * and a piece's place in it both read it ({@see HardwareList}).
     *
     * @param  ?HardwareType  $type  Only hardware of this type; null for every type.
     * @param  list<HardwareState>  $states  Only hardware that stands in one of these now; none for every state.
     * @param  ?list<int>  $within  Only hardware that belongs to one of these areas, by row key; null for all.
     * @param  ?list<int>  $inAreas  Only hardware that belongs to one of these areas, by row key, an area and every area inside it; null for any.
     * @param  Tool|Area|null  $location  Only hardware located here; null for any.
     * @return Builder<Hardware>
     */
    public function listQuery(?HardwareType $type, array $states, ?array $within = null, ?array $inAreas = null, Tool|Area|null $location = null): Builder
    {
        $now = $this->now()->format(IntegrationKey::MOMENT_FORMAT);
        $query = Hardware::query();
        foreach ([$within, $inAreas] as $keys) {
            if ($keys !== null) {
                $keys === [] ? $query->whereRaw('false') : $query->whereRaw(self::AREA_SQL.' IN ('.implode(', ', array_fill(0, count($keys), '?')).')', $keys);
            }
        }
        if ($location !== null) {
            $query->where($location instanceof Tool ? 'tool_id' : 'area_id', $location->id);
        }
        if ($type !== null) {
            $query->where('type', $type->value);
        }
        if ($states !== []) {
            $query->where(function (Builder $either) use ($states, $now): void {
                foreach ($states as $state) {
                    $either->orWhere(function (Builder $one) use ($state, $now): void {
                        $this->whereState($one, $state, $now);
                    });
                }
            });
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /**
     * What the keys of some pieces say of each now: where it stands, its key that works, and what was
     * last seen through it, in a fixed number of statements for all of them.
     *
     * @param  list<Hardware>  $hardware  The pieces.
     * @return array<int, HardwareFacts> By the piece's row key.
     */
    public function factsOf(array $hardware): array
    {
        if ($hardware === []) {
            return [];
        }
        $now = $this->now();
        $keys = IntegrationKey::query()->whereIn('hardware_id', array_map(static fn (Hardware $piece): int => $piece->id, $hardware))->orderBy('id')->get()->all();
        /** @var array<int, IntegrationKey> $newest By the piece's row key. */
        $newest = [];
        /** @var array<int, IntegrationKey> $working By the piece's row key. */
        $working = [];
        foreach ($keys as $key) {
            $hardwareId = (int) $key->hardware_id;
            $newest[$hardwareId] = $key;
            if ($key->isLiveAt($now)) {
                $working[$hardwareId] = $key;
            }
        }
        $chosen = [];
        foreach ($hardware as $piece) {
            $key = $working[$piece->id] ?? $newest[$piece->id] ?? null;
            if ($key !== null) {
                $chosen[$key->id] = $key;
            }
        }
        $seen = $this->health->of(array_values($chosen));
        $facts = [];
        foreach ($hardware as $piece) {
            $key = $working[$piece->id] ?? $newest[$piece->id] ?? null;
            $keySeen = $key === null ? null : $seen[$key->id] ?? null;
            $state = match (true) {
                $piece->retired_at !== null => HardwareState::Retired,
                isset($working[$piece->id]) => $this->isOffline($working[$piece->id], $keySeen, $now) ? HardwareState::Offline : HardwareState::Online,
                isset($newest[$piece->id]) => HardwareState::Revoked,
                default => HardwareState::NotSetUp,
            };
            $facts[$piece->id] = new HardwareFacts($state, $state->hasWorkingKey() ? $key : null, $keySeen);
        }

        return $facts;
    }

    /**
     * Move every reference to a person merged into another to the person kept, through the audit path.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function moveReferences(Person $from, Person $to): void
    {
        $pointing = $this->keyColumns->isThere('hardware.pointed_by_person_id');
        $query = Hardware::query()->where('added_by_person_id', $from->id)->orWhere('release_ordered_by_person_id', $from->id)->orWhere('unlock_started_by_person_id', $from->id);
        if ($pointing) {
            $query->orWhere('pointed_by_person_id', $from->id);
        }
        foreach ($query->orderBy('id')->lockForUpdate()->get() as $piece) {
            if ($piece->added_by_person_id === $from->id) {
                $piece->added_by_person_id = $to->id;
            }
            if ($piece->release_ordered_by_person_id === $from->id) {
                $piece->release_ordered_by_person_id = $to->id;
            }
            if ($piece->unlock_started_by_person_id === $from->id) {
                $piece->unlock_started_by_person_id = $to->id;
            }
            if ($pointing && $piece->pointed_by_person_id === $from->id) {
                $piece->pointed_by_person_id = $to->id;
            }
            $piece->save();
        }
    }

    /**
     * Revoke every key of a piece that is not revoked yet. Revoking a key ends, as stopped, every open tool
     * session it opened ({@see IntegrationKeyService::revoke()}): a reader that can no longer speak for its
     * tool holds it in use no longer (ACC-9).
     *
     * @param  Hardware  $hardware  The piece, locked.
     */
    private function revokeKeysOf(Hardware $hardware): void
    {
        foreach (IntegrationKey::query()->where('hardware_id', $hardware->id)->whereNull('revoked_at')->orderBy('id')->get() as $key) {
            $this->keys->revoke($key);
        }
    }

    /**
     * End, as stopped, every open tool session a piece's keys opened, as it is moved or taken from its
     * place: a reader no longer at its tool cannot speak for it (ACC-9).
     *
     * @param  Hardware  $hardware  The piece, locked.
     */
    private function stopSessionsOf(Hardware $hardware): void
    {
        $keys = IntegrationKey::query()->where('hardware_id', $hardware->id)->orderBy('id')->pluck('id')->all();
        $this->sessions->stopOpenedBy(array_values(array_map(static fn (mixed $id): int => (int) $id, $keys)));
    }

    /**
     * Change a piece that is not retired, under a lock, saving it where the change changed anything.
     *
     * @param  Hardware  $hardware  The piece, read before the transaction.
     * @param  \Closure(Hardware): (Hardware|Refusal)  $change  The change, on the locked copy.
     */
    private function act(Hardware $hardware, \Closure $change): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $change): Hardware|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changed = $change($locked);
            if ($changed instanceof Hardware && $changed->isDirty()) {
                $fields = HardwareChanges::fieldsOf($changed->getDirty());
                $changed->save();
                $this->changes->announce($changed, $fields);
            }

            return $changed;
        });
    }

    /**
     * Whether a piece with a working key is offline at a moment: its key has a pace, and was last seen, or
     * made where it was never seen, longer ago than that pace and the ten seconds a stamp may lag
     * ({@see KeyHealth::STAMP_EVERY_SECONDS}). A key with no pace is never offline. The list's filter asks
     * the same of the database ({@see offlineCondition()}).
     *
     * @param  IntegrationKey  $working  Its working key.
     * @param  ?KeyHealthFacts  $seen  When that key was last seen; null where it never was.
     * @param  CarbonImmutable  $now  The moment.
     */
    private function isOffline(IntegrationKey $working, ?KeyHealthFacts $seen, CarbonImmutable $now): bool
    {
        if ($working->heartbeat_interval_seconds === null) {
            return false;
        }
        $since = CarbonImmutable::instance($seen->lastUsedAt ?? $working->created_at);

        return $since->addSeconds($working->heartbeat_interval_seconds + KeyHealth::STAMP_EVERY_SECONDS) < $now;
    }

    /**
     * Keep a query over the hardware to the pieces that stand so at a moment.
     *
     * @param  Builder<Hardware>  $query  The query.
     * @param  HardwareState  $state  Which.
     * @param  string  $now  The moment, as the database takes it.
     */
    private function whereState(Builder $query, HardwareState $state, string $now): void
    {
        if ($state === HardwareState::Retired) {
            $query->whereNotNull('retired_at');

            return;
        }
        $query->whereNull('retired_at');
        [$offline, $bindings] = $this->offlineCondition($now);
        match ($state) {
            HardwareState::Online => $query->whereRaw(self::WORKING_KEY_SQL, [$now])->whereRaw("NOT ({$offline})", $bindings),
            HardwareState::Offline => $query->whereRaw(self::WORKING_KEY_SQL, [$now])->whereRaw("({$offline})", $bindings),
            HardwareState::Revoked => $query->whereRaw('NOT '.self::WORKING_KEY_SQL, [$now])->whereRaw(self::ANY_KEY_SQL),
            HardwareState::NotSetUp => $query->whereRaw('NOT '.self::ANY_KEY_SQL),
        };
    }

    /**
     * Whether a piece with a working key is offline, as SQL over a row of `hardware`, and its values: the
     * statement of {@see isOffline()} for the database, by the pace of its newest working key. It is asked
     * only beside a working key.
     *
     * @param  string  $now  The moment, as the database takes it.
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function offlineCondition(string $now): array
    {
        $due = '(SELECT COALESCE(key_activity.last_used_at, integration_keys.created_at) + make_interval(secs => integration_keys.heartbeat_interval_seconds + '.KeyHealth::STAMP_EVERY_SECONDS.') '
            .'FROM integration_keys LEFT JOIN key_activity ON key_activity.integration_key_id = integration_keys.id '
            .'WHERE integration_keys.hardware_id = hardware.id AND integration_keys.revoked_at IS NULL AND (integration_keys.expires_at IS NULL OR integration_keys.expires_at > ?::timestamptz) '
            .'ORDER BY integration_keys.id DESC LIMIT 1)';

        // A key with no pace leaves the moment null, which is never offline.
        return [
            "COALESCE({$due} < ?::timestamptz, false)",
            [$now, $now],
        ];
    }

    /**
     * Whether a tool or an area has as much hardware located at it as it may, retired pieces not counted.
     *
     * @param  Tool|Area  $location  The tool or the area, locked.
     */
    private function isFull(Tool|Area $location): bool
    {
        return Hardware::query()->where($location instanceof Tool ? 'tool_id' : 'area_id', $location->id)->whereNull('retired_at')->count() >= PlaceAnswers::MOST_HARDWARE;
    }

    /**
     * The refusal of a choice of what a piece reads while the update that keeps it has not run.
     */
    private static function credentialTypesPending(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'You can\'t choose what hardware reads until the update finishes.', 'The migration that adds hardware.credential_types has not run.');
    }

    /**
     * Give a new piece the types of credential it reads at first, where the column is there: those
     * chosen, or its type's starting list.
     *
     * @param  Hardware  $hardware  The piece, not saved yet.
     * @param  HardwareType  $type  Its type.
     * @param  ?list<AccessCredentialType>  $chosen  The types chosen, one or more; null for none chosen.
     */
    private function readsAtFirst(Hardware $hardware, HardwareType $type, ?array $chosen): void
    {
        if ($this->credentialTypesColumn->isThere()) {
            $hardware->readCredentialTypes($chosen ?? $type->startingCredentialTypes());
        }
    }

    /**
     * The refusal of a location that has as much hardware as it may.
     */
    private static function locationFull(): Refusal
    {
        return new Refusal(
            RefusalCode::LocationFull,
            'This place already has as much hardware as it may, eight pieces. Move one away first.',
            'The tool or area has eight pieces of hardware located at it that are not retired.',
        );
    }

    /**
     * The piece read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  Hardware  $hardware  The copy read before the transaction.
     */
    private function locked(Hardware $hardware): ?Hardware
    {
        return Hardware::query()->whereKey($hardware->id)->lockForUpdate()->first();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
