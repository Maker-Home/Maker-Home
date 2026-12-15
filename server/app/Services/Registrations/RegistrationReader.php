<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Sessions\ProgramType;
use App\Models\Ledger\InvoiceLine;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;
use App\Support\Sessions\SeatsTaken;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Registrations for sessions as they stand (docs/design.md EVT-3, EVT-6, POR-8, ADM-1): one by its id, the
 * live ones of a person or a session, a page of them, the seats they take, and the lines of the invoice a
 * registration's seat is on. It reads and never writes.
 */
final readonly class RegistrationReader
{
    /** How a moment is written to compare with a registration's, to the microsecond and with its zone. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The types of line a registration is billed by. */
    public const array LINE_TYPES = [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee];

    /**
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * A registration by its public id; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Registration
    {
        return Registration::query()->where('public_id', $publicId)->first();
    }

    /**
     * A registration by its row key, as a record that names it holds it; null for none.
     *
     * @param  int  $key  The row key.
     */
    public function byKey(int $key): ?Registration
    {
        return Registration::query()->whereKey($key)->first();
    }

    /**
     * The seats the registrations not canceled take of some sessions, as {@see SeatsTaken} asks: one each,
     * and one for each guest it brings.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, int> By row key; a session with none is left out.
     */
    public function seatsTaken(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }

        return array_map(static fn (mixed $count): int => (int) $count, Registration::query()->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')
            ->selectRaw('session_id, count(*) + sum(guest_count) as taken')->groupBy('session_id')->pluck('taken', 'session_id')->all());
    }

    /**
     * The seats the registrations not canceled take of each pricing level at some sessions, as
     * {@see SeatsTaken()} counts them: each registration and its guests, under the level it names.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, array<int, int>> By the sessions' row keys, then by the levels' row keys; a session or a level none takes is left out.
     */
    public function seatsTakenByLevel(array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $taken = [];
        foreach (Registration::query()->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')
            ->selectRaw('session_id, pricing_level_id, count(*) + sum(guest_count) as taken')->groupBy('session_id', 'pricing_level_id')->toBase()->get() as $row) {
            /** @var object{session_id: int, pricing_level_id: int, taken: int|string} $row */
            $taken[(int) $row->session_id][(int) $row->pricing_level_id] = (int) $row->taken;
        }

        return $taken;
    }

    /**
     * The registrations a purchase made, the oldest first.
     *
     * @param  int  $purchaseKey  The purchase's row key.
     * @return list<Registration>
     */
    public function ofPurchase(int $purchaseKey): array
    {
        return array_values(Registration::query()->where('purchase_id', $purchaseKey)->orderBy('id')->get()->all());
    }

    /**
     * The registrations not canceled that some people hold for one session.
     *
     * @param  int  $sessionKey  The session's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, Registration> By the person's row key; one with none is left out.
     */
    public function liveOfPeople(int $sessionKey, array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $live = [];
        foreach (Registration::query()->where('session_id', $sessionKey)->whereIn('person_id', $personKeys)->whereNull('canceled_at')->get() as $registration) {
            $live[$registration->person_id] = $registration;
        }

        return $live;
    }

    /**
     * The sessions among some that each of some people holds a registration for that is not canceled, in one
     * statement for them all.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, list<int>> By the person's row key, the sessions' row keys, each once; a person who holds none is left out.
     */
    public function liveSessionKeysOfEach(array $personKeys, array $sessionKeys): array
    {
        $held = [];
        if ($personKeys === [] || $sessionKeys === []) {
            return $held;
        }
        foreach (Registration::query()->whereIn('person_id', $personKeys)->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')->toBase()->get(['person_id', 'session_id'])->all() as $row) {
            $row = (array) $row;
            $held[(int) $row['person_id']][(int) $row['session_id']] = (int) $row['session_id'];
        }

        return array_map(array_values(...), $held);
    }

    /**
     * The registrations not canceled that one person holds for some sessions.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, Registration> By the session's row key; one with none is left out.
     */
    public function liveOfSessions(int $personKey, array $sessionKeys): array
    {
        if ($sessionKeys === []) {
            return [];
        }
        $live = [];
        foreach (Registration::query()->where('person_id', $personKey)->whereIn('session_id', $sessionKeys)->whereNull('canceled_at')->get() as $registration) {
            $live[$registration->session_id] = $registration;
        }

        return $live;
    }

    /**
     * The sessions one person holds a registration for that is not canceled.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int> The sessions' row keys, each once, in no order a caller relies on.
     */
    public function liveSessionKeysOf(int $personKey): array
    {
        return array_values(array_unique(array_map(static fn (mixed $key): int => (int) $key, Registration::query()->where('person_id', $personKey)->whereNull('canceled_at')->pluck('session_id')->all())));
    }

    /**
     * The people registered for one session at a moment: those whose registration was confirmed by then and
     * not canceled by then, as {@see Registration::state()} reads its moments, a seat canceled for a refund
     * among the canceled. Read in one statement.
     *
     * @param  int  $sessionKey  The session's row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $personKeys  Only these people; null for everyone.
     * @return list<int> The people's row keys, each once, the first registered first.
     */
    public function registeredAt(int $sessionKey, \DateTimeImmutable $at, ?array $personKeys = null): array
    {
        if ($personKeys === []) {
            return [];
        }
        $when = CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT);
        $query = Registration::query()->where('session_id', $sessionKey)->where('confirmed_at', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('canceled_at')->orWhere('canceled_at', '>', $when);
            });
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }

        return array_values(array_unique(array_map(intval(...), $query->orderBy('id')->pluck('person_id')->all())));
    }

    /**
     * Of some sessions, those some people are registered for at a moment, by the rule {@see registeredAt()} reads
     * one session's people by: a registration confirmed by then and not canceled by then. Read in one statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The sessions' row keys, each once.
     */
    public function sessionsRegisteredForAt(array $personKeys, array $sessionKeys, \DateTimeImmutable $at): array
    {
        if ($personKeys === [] || $sessionKeys === []) {
            return [];
        }
        $when = CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT);
        $query = Registration::query()->whereIn('session_id', $sessionKeys)->whereIn('person_id', $personKeys)->where('confirmed_at', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('canceled_at')->orWhere('canceled_at', '>', $when);
            });

        return array_values(array_unique(array_map(intval(...), $query->distinct()->pluck('session_id')->all())));
    }

    /**
     * The people registered for any class of some programs at a moment, by the rule {@see confirmedForClassesAt()}
     * states. Read in one statement.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The people's row keys, each once, the first registered first.
     */
    public function registeredForProgramsAt(array $programKeys, \DateTimeImmutable $at): array
    {
        if ($programKeys === []) {
            return [];
        }
        $query = $this->confirmedForClassesAt($at)->whereIn('sessions.program_id', $programKeys);

        return array_values(array_unique(array_map(intval(...), $query->orderBy('registrations.id')->pluck('registrations.person_id')->all())));
    }

    /**
     * The programs some people were registered for a class of at a moment, by the rule
     * {@see confirmedForClassesAt()} states, whatever their number. Read in one statement.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The programs' public ids, each once.
     */
    public function programsRegisteredForAt(array $personKeys, \DateTimeImmutable $at): array
    {
        if ($personKeys === []) {
            return [];
        }
        $query = $this->confirmedForClassesAt($at)->join('programs', 'programs.id', '=', 'sessions.program_id')
            ->whereIn('registrations.person_id', $personKeys);

        return array_values(array_map(strval(...), $query->distinct()->pluck('programs.public_id')->all()));
    }

    /**
     * The one rule of who is registered for a session of a program at a moment: a registration confirmed by then and
     * not canceled by then, as {@see registeredAt()} reads one event's, for a session of a program that is not
     * canceled by then, a draft as well as one published (the import brings a draft session with its
     * registrations), before, during or after it, whether or not the person came.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return Builder<Registration>
     */
    private function confirmedForClassesAt(\DateTimeImmutable $at): Builder
    {
        $when = CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT);

        return Registration::query()->join('sessions', 'sessions.id', '=', 'registrations.session_id')
            ->whereIn('sessions.program_id', Program::query()->select('id')->where('type', ProgramType::ClassProgram->value))
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('sessions.canceled_at')->orWhere('sessions.canceled_at', '>', $when);
            })
            ->where('registrations.confirmed_at', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('registrations.canceled_at')->orWhere('registrations.canceled_at', '>', $when);
            });
    }

    /**
     * The registrations not canceled of one session, the oldest first.
     *
     * @param  int  $sessionKey  The session's row key.
     * @return list<Registration>
     */
    public function liveOfSession(int $sessionKey): array
    {
        return array_values(Registration::query()->where('session_id', $sessionKey)->whereNull('canceled_at')->orderBy('id')->get()->all());
    }

    /**
     * One page of registrations, in the filter's order, the oldest first where it names none. Where only
     * some may be shown, the others are left out before the page is cut, so neither a count nor an empty
     * page tells of them.
     *
     * @param  RegistrationFilter  $filter  Which.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?\Closure(list<Registration>): list<Registration>  $shown  Of every registration the filter holds, those the page may show; null for all.
     * @return Page<Registration>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RegistrationFilter $filter, PageRequest $page, ?\Closure $shown = null): Page|Refusal
    {
        $query = Registration::query();
        if ($filter->sort === null) {
            $query->orderBy('id');
        } else {
            $direction = $filter->sort->isDescending() ? 'desc' : 'asc';
            foreach ($filter->sort->columns() as $column) {
                $query->orderBy($column, $direction);
            }
        }
        if ($filter->personKey !== null) {
            $query->where('person_id', $filter->personKey);
        }
        if ($filter->sessionKey !== null) {
            $query->where('session_id', $filter->sessionKey);
        }
        if ($shown !== null) {
            $kept = array_map(static fn (Registration $registration): int => $registration->id, $shown(array_values((clone $query)->get()->all())));
            $query->whereKey($kept);
        }

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<Registration>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * The lines a registration is billed by, its seat's and its materials', in the order they were raised:
     * those of the invoice it was registered on, then those a change to a dearer pricing level raised on an
     * invoice of their own (EVT-44).
     *
     * @param  Registration  $registration  The registration.
     * @return list<InvoiceLine>
     */
    public function linesOf(Registration $registration): array
    {
        return array_values(InvoiceLine::query()->where('for_record', $registration->public_id)
            ->whereIn('type', array_map(static fn (InvoiceLineType $type): string => $type->value, self::LINE_TYPES))->orderBy('invoice_id')->orderBy('position')->get()->all());
    }
}
