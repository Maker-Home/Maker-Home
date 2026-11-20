<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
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
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Hardware\Demonstration;
use App\Support\Hardware\HardwareFacts;
use App\Support\Hardware\HardwareKeyMade;
use App\Support\Hardware\Screen;
use App\Support\Hardware\SetUpCodeText;
use App\Support\Hardware\SetUpStarted;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\IntegrationKeys\KeyText;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;

/**
 * The hardware (docs/design.md D38, R586, R519, R576, INT-14): the one place a piece is added, set up,
 * changed, located, revoked and retired, told what to show and put in a demonstration, found and
 * listed, and where what its keys say of it is worked out.
 *
 * A piece is located at one tool or one area, or nowhere (HW-5), and at most eight pieces that are not
 * retired are located at one; the place is locked by the caller before it is counted, so two acts at once
 * count in turn. Moving a piece changes its row and never its key.
 *
 * Adding a piece makes its record and a set-up code. A code is {@see SetUpCodeText}: shown once, kept as
 * its fingerprint alone, good once and for {@see SET_UP_MINUTES} minutes, and a new code takes the place
 * of one that waits. A code is made only for a piece that holds no working key: one that is set up is
 * revoked first. The key is made only when the hardware hands its code in, by the system, holding the type's
 * permissions, so no person ever sees it; any key the hardware still had is revoked then. Handing a code in reads the hardware again under a lock and uses the code in the same
 * transaction as the key is made, so of two hand-ins at once one makes the key and the other finds the
 * code used.
 *
 * Revoking revokes the key, and the record stays: setting it up again brings it back. Revoking, retiring,
 * setting up again, moving a piece and taking it from its place each end, as stopped, the open tool
 * session the piece's key opened, in the act's own transaction, since a reader whose key no longer works cannot end it itself. Retiring is for
 * hardware that is gone: its key is revoked, a waiting code stops working, and nothing is done with it
 * any more but reading it. Every act reads the piece again under a lock inside its transaction and
 * decides from that copy, and writes nothing where nothing changes, so one change is one audit entry
 * under whoever made it.
 *
 * Where a piece stands is worked out from its record and its keys and is never stored, by the first that
 * fits: retired; not set up where no key was ever made for it; revoked where it had keys and none works;
 * offline where its working key was last seen, or made where never seen, longer ago than its type's pace
 * and the ten seconds a stamp may lag the call it records ({@see KeyHealth}); and otherwise online.
 */
final readonly class HardwareService
{
    /** How long a set-up code works, in minutes. */
    public const int SET_UP_MINUTES = 10;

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
     * @param  RandomSource  $random  Makes each set-up code.
     * @param  ClockInterface  $clock  The time now.
     * @param  CursorPager  $pager  Pages the list.
     * @param  IntegrationKeyService  $keys  Makes and revokes the hardware's keys.
     * @param  KeyHealth  $health  When each key last called, and what it said of itself.
     * @param  SettingsReader  $settings  How long a demonstration lasts where no end is given.
     * @param  KeyColumns  $keyColumns  Writes who added a piece and who started its set-up.
     * @param  CredentialTypesColumn  $credentialTypesColumn  Whether a piece keeps the types of credential it reads yet.
     * @param  ToolSessions  $sessions  Ends the open tool sessions of a piece's keys as it is moved or taken from its place.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RandomSource $random,
        private ClockInterface $clock,
        private CursorPager $pager,
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private SettingsReader $settings,
        private KeyColumns $keyColumns,
        private CredentialTypesColumn $credentialTypesColumn,
        private ToolSessions $sessions,
    ) {}

    /**
     * Add a piece of hardware, with a set-up code, located where it is to be, or nowhere. The area it
     * belongs to follows from its location and is not kept apart (docs/design.md P6). The caller has its
     * actor set.
     *
     * @param  string  $name  What it is called, 1 to 100 characters.
     * @param  HardwareType  $type  Its type.
     * @param  ActedBy  $by  Who adds it: a person, or an integration key, who also starts its set-up.
     * @param  Tool|Area|null  $location  Where it is located, of a type its type allows, not retired and locked; null for nowhere.
     * @param  ?list<AccessCredentialType>  $credentialTypes  The types of credential it reads, one or more;
     *                                                        null for its type's starting list.
     * @return SetUpStarted|Refusal The code, or a refusal with code `locationFull` where the location has
     *                              as much hardware as it may, or `unavailable` for types chosen while
     *                              the update that keeps them has not run.
     */
    public function add(string $name, HardwareType $type, ActedBy $by, Tool|Area|null $location = null, ?array $credentialTypes = null): SetUpStarted|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($name, $type, $by, $location, $credentialTypes): SetUpStarted|Refusal {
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
                'set_up_fingerprint' => null,
                'set_up_expires_at' => null,
                'screen_layout' => null,
                'screen_values' => null,
                'demonstration_name' => null,
                'demonstration_ends_at' => null,
                'retired_at' => null,
            ]);
            $this->readsAtFirst($hardware, $type, $credentialTypes);

            return $this->withCode($hardware, $by);
        });
    }

    /**
     * Add a piece of hardware with a key whose text is given, as the development samples add their bench
     * reader so that a reader running with that text goes on working. The caller has its actor set.
     *
     * @param  string  $name  What it is called.
     * @param  HardwareType  $type  Its type.
     * @param  KeyText  $text  Its key's text.
     * @param  Person  $by  Who adds it.
     * @param  ?list<AccessCredentialType>  $credentialTypes  The types of credential it reads, one or more;
     *                                                        null for its type's starting list.
     *
     * @throws \LogicException In production, where every key's text comes from the random source.
     */
    public function addKnown(string $name, HardwareType $type, #[\SensitiveParameter] KeyText $text, Person $by, ?array $credentialTypes = null): HardwareKeyMade
    {
        return $this->connections->connection()->transaction(function () use ($name, $type, $text, $by, $credentialTypes): HardwareKeyMade {
            $hardware = new Hardware([
                'name' => $name,
                'type' => $type->value,
                'added_by_person_id' => $by->id,
                'set_up_by_person_id' => $by->id,
                'set_up_fingerprint' => null,
                'set_up_expires_at' => null,
                'screen_layout' => null,
                'screen_values' => null,
                'demonstration_name' => null,
                'demonstration_ends_at' => null,
                'added_for_area_id' => null,
                'tool_id' => null,
                'area_id' => null,
                'retired_at' => null,
            ]);
            $this->readsAtFirst($hardware, $type, $credentialTypes);
            $hardware->save();
            $key = $this->keys->makeKnown($text, $name, $type->givenAtMaking(), $by->publicId(), null, $hardware->id);

            return new HardwareKeyMade($hardware, $key);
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
     * Start setting a piece up: a new set-up code, in place of any that waits. Only a piece that holds no
     * working key is set up, so a key is replaced by revoking the piece first. The caller has its actor
     * set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @param  ActedBy  $by  Who starts it: a person, who becomes the maker of the key it brings, or an
     *                       integration key, whose maker becomes the maker of that key.
     * @return SetUpStarted|Refusal The code, or a refusal with code `notFound` for a piece that is
     *                              retired, or gone, by the time it is locked, or `alreadySetUp` for
     *                              one that holds a working key, online or offline.
     */
    public function startSetUp(Hardware $hardware, ActedBy $by): SetUpStarted|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware, $by): SetUpStarted|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            if ($this->factsOf([$locked])[$locked->id]->state->hasWorkingKey()) {
                return new Refusal(
                    RefusalCode::AlreadySetUp,
                    'This hardware is already set up. Revoke it first to set it up again.',
                    'The hardware holds a working key, and a set-up code is made only for hardware that holds none (R586).',
                );
            }

            return $this->withCode($locked, $by);
        });
    }

    /**
     * Hand in a set-up code: the hardware it waits for is given a new key, of its type's shape, made by
     * the person who started the set-up, or for a set-up an integration key started, by that key's maker,
     * whose authority bounds the key; and any key it had is revoked. The code is used. The caller has its
     * actor set, and is the system: no person is calling.
     *
     * @param  string  $presented  The code, exactly as sent, a secret.
     * @return HardwareKeyMade|Refusal The key and the hardware, or a refusal with code `notFound` for a
     *                                 text that is not a code, a code nobody was given, one used, one past
     *                                 its end, and one of hardware retired, alike.
     */
    public function setUp(#[\SensitiveParameter] string $presented): HardwareKeyMade|Refusal
    {
        $code = SetUpCodeText::parse($presented);
        if ($code === null) {
            return StandardRefusals::notFound();
        }
        $fingerprint = $code->fingerprint();
        $found = Hardware::query()->where('set_up_fingerprint', $fingerprint)->first();
        if ($found === null) {
            return StandardRefusals::notFound();
        }

        return $this->connections->connection()->transaction(function () use ($found, $fingerprint): HardwareKeyMade|Refusal {
            $locked = $this->locked($found);
            $now = $this->now();
            if ($locked === null || $locked->retired_at !== null || $locked->set_up_fingerprint === null
                || ! hash_equals($locked->set_up_fingerprint, $fingerprint) || $locked->setUpEndsAfter($now) === null) {
                return StandardRefusals::notFound();
            }
            $maker = $this->setUpMaker($locked);
            if ($maker === null) {
                throw new \LogicException('A set-up code is made by a person on record, or by a key whose maker is, who stays on record or is merged into one.');
            }
            $locked->set_up_fingerprint = null;
            $locked->set_up_expires_at = null;
            $locked->save();
            $this->revokeKeysOf($locked);
            $type = $locked->typeOf();
            $key = $this->keys->make($locked->name, $type->givenAtMaking(), null, $type->heartbeatIntervalSeconds(), $maker->publicId(), null, $locked->id);

            return new HardwareKeyMade($locked, $key);
        });
    }

    /**
     * Revoke a piece: its key is revoked, now, and a waiting code is left to be used. A piece with no key
     * that works is left as it is. The caller has its actor set.
     *
     * @param  Hardware  $hardware  The piece the path named, read before the transaction.
     * @return Hardware|Refusal The piece as it now stands, or a refusal with code `notFound` for one gone
     *                          by the time it is locked.
     */
    public function revokeKey(Hardware $hardware): Hardware|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($hardware): Hardware|Refusal {
            $locked = $this->locked($hardware);
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            $this->revokeKeysOf($locked);

            return $locked;
        });
    }

    /**
     * Retire a piece that is gone: its key is revoked, a waiting code stops working, and it is kept on
     * record only. A piece already retired is left as it is. The caller has its actor set.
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
            $locked->set_up_fingerprint = null;
            $locked->set_up_expires_at = null;
            $locked->retired_at = $this->now();
            $locked->save();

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

            return $locked;
        });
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
     * The hardware a key was made for; null for a key made for none. While the table's migration is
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
     * One page of the hardware, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?HardwareType  $type  Only hardware of this type; null for every type.
     * @param  list<HardwareState>  $states  Only hardware that stands in one of these; none for every state.
     * @param  ?list<int>  $within  Only hardware that belongs to one of these areas, by row key; null for all.
     * @param  ?list<int>  $inAreas  Only hardware that belongs to one of these areas, by row key, an area and every area inside it; null for any.
     * @param  Tool|Area|null  $location  Only hardware located here; null for any.
     * @return Page<Hardware>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?HardwareType $type, array $states, ?array $within = null, ?array $inAreas = null, Tool|Area|null $location = null): Page|Refusal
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
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('name')->orderBy('id');

        /** @var Page<Hardware>|Refusal */
        return $this->pager->page($ordered, $page);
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
                isset($working[$piece->id]) => $this->isOffline($piece, $working[$piece->id], $keySeen, $now) ? HardwareState::Offline : HardwareState::Online,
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
        $query = Hardware::query()->where('added_by_person_id', $from->id)->orWhere('set_up_by_person_id', $from->id);
        if ($pointing) {
            $query->orWhere('pointed_by_person_id', $from->id);
        }
        foreach ($query->orderBy('id')->lockForUpdate()->get() as $piece) {
            if ($piece->added_by_person_id === $from->id) {
                $piece->added_by_person_id = $to->id;
            }
            if ($piece->set_up_by_person_id === $from->id) {
                $piece->set_up_by_person_id = $to->id;
            }
            if ($pointing && $piece->pointed_by_person_id === $from->id) {
                $piece->pointed_by_person_id = $to->id;
            }
            $piece->save();
        }
    }

    /**
     * Give a piece a new set-up code and save it.
     *
     * @param  Hardware  $hardware  The piece, new or locked.
     * @param  ActedBy  $by  Who starts the set-up: a person, or an integration key.
     */
    private function withCode(Hardware $hardware, ActedBy $by): SetUpStarted
    {
        $code = SetUpCodeText::made($this->random);
        $endsAt = $this->now()->addMinutes(self::SET_UP_MINUTES);
        $hardware->set_up_fingerprint = $code->fingerprint();
        $hardware->set_up_expires_at = $endsAt;
        $hardware->fill($this->keyColumns->columns($by, 'hardware', 'set_up'));
        $hardware->save();

        return new SetUpStarted($hardware, $code, $endsAt->toDateTimeImmutable());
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
                $changed->save();
            }

            return $changed;
        });
    }

    /**
     * Whether a piece with a working key is offline at a moment: its key was last seen, or made where it
     * was never seen, longer ago than its type's pace and the ten seconds a stamp may lag ({@see KeyHealth::STAMP_EVERY_SECONDS}). The list's
     * filter asks the same of the database ({@see offlineCondition()}).
     *
     * @param  Hardware  $hardware  The piece.
     * @param  IntegrationKey  $working  Its working key.
     * @param  ?KeyHealthFacts  $seen  When that key was last seen; null where it never was.
     * @param  CarbonImmutable  $now  The moment.
     */
    private function isOffline(Hardware $hardware, IntegrationKey $working, ?KeyHealthFacts $seen, CarbonImmutable $now): bool
    {
        $since = CarbonImmutable::instance($seen->lastUsedAt ?? $working->created_at);

        return $since->addSeconds($hardware->typeOf()->heartbeatIntervalSeconds() + KeyHealth::STAMP_EVERY_SECONDS) < $now;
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
     * statement of {@see isOffline()} for the database. It is asked only beside a working key.
     *
     * @param  string  $now  The moment, as the database takes it.
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function offlineCondition(string $now): array
    {
        $expected = 'CASE hardware.type';
        $bindings = [];
        foreach (HardwareType::cases() as $type) {
            $expected .= ' WHEN ? THEN ?::integer';
            $bindings[] = $type->value;
            $bindings[] = $type->heartbeatIntervalSeconds();
        }
        $expected .= ' END';
        $since = '(SELECT COALESCE(key_activity.last_used_at, integration_keys.created_at) FROM integration_keys LEFT JOIN key_activity ON key_activity.integration_key_id = integration_keys.id '
            .'WHERE integration_keys.hardware_id = hardware.id AND integration_keys.revoked_at IS NULL AND (integration_keys.expires_at IS NULL OR integration_keys.expires_at > ?::timestamptz) '
            .'ORDER BY integration_keys.id DESC LIMIT 1)';

        return [
            "{$since} + make_interval(secs => ({$expected}) + ".KeyHealth::STAMP_EVERY_SECONDS.') < ?::timestamptz',
            [$now, ...$bindings, $now],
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
     * Who makes the key a piece's set-up code brings: the person who started the set-up, or the maker of the
     * integration key that started it, read where they were merged into another record; null where neither
     * is on record.
     *
     * @param  Hardware  $hardware  The piece, locked.
     */
    private function setUpMaker(Hardware $hardware): ?Person
    {
        if ($hardware->set_up_by_person_id !== null) {
            return Person::query()->whereKey($hardware->set_up_by_person_id)->first();
        }
        $key = $hardware->set_up_by_integration_key_id === null ? null : IntegrationKey::query()->whereKey($hardware->set_up_by_integration_key_id)->first();

        return $key === null ? null : ($this->keys->makersOf([$key])[$key->id] ?? null);
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
