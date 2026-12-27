<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Programs\ProgramSort;
use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramAccessArea;
use App\Models\Programs\ProgramAccessTool;
use App\Models\Programs\ProgramAgeLine;
use App\Models\Programs\ProgramCategory;
use App\Models\Programs\ProgramDocument;
use App\Models\Sessions\Session;
use App\Services\Demand\Demand;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\Sessions\AgeLineCheck;
use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRecords;
use App\Services\Sessions\SessionTermsReader;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RequestMemo;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\AgeLines;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\StatedTerms;
use App\Support\Sessions\WhoCanCome;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Programs (EVT-1, EVT-5, AGE-4, PRM-13): the one place a program, its categories and its lines for the age
 * bands are made, changed, retired, found and listed.
 *
 * Who may do which is the permission function's; each change, of a line or a category as of the program, is
 * audited. A program's rules, who can come, whether the agreements of its place are asked, its name, text and
 * categories, its pricing levels, length and seats are every session's of it, read from here at each moment
 * (P6), so a change holds for them all from that moment; what a person has paid, and a purchase already open,
 * keep their own amounts (P7). A price of a pricing level, the materials fee, the length or the seats are null
 * where the program gives none, and zero is free: nothing here turns one into the other. Its pricing levels
 * are given whole ({@see PricingLevels}). Every price is in the organization's currency, or the call is
 * refused. A line names its band by the age the band starts at, as the bands are set at the moment it is given
 * ({@see AgeLineCheck}); the lines sent replace the program's whole, and a band left out has no row and reads
 * alone, but for a new program, where a band left out starts from its default line. A change takes the
 * program's row for update, so two changes of one program take turns. A program is retired, never deleted, and
 * a retired one is still found by its id and by its key, since a session made from it names it. Nothing here
 * writes a session but the record of one that is over, before a change. A price a published session still to
 * come needs is never cleared from a level. What a session's registrations open (EVT-34) is taken when the
 * session is made: a program made with none sent starts with {@see SessionAccess::starting()}, one sent
 * replaces it whole, and a later change of it changes no session. Its places come here found and reached by
 * the caller; this decides nothing of who may enter. Its roster type is a key some part declares
 * ({@see RosterTypes}); a key not declared is refused, and one kept whose declaration is gone stays as it is
 * until a change sends another. Its roster scope says whom its instructors see ({@see RosterScope}); who may
 * set which is {@see ProgramCertifications}'s.
 */
final readonly class Programs implements ProgramRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  AgeLineCheck  $ageLines  Checks each line against the bands as set now.
     * @param  ClockInterface  $clock  The moment a program is retired.
     * @param  CategoryRepository  $categories  The categories a program names.
     * @param  SessionRecords  $records  Records what each session of a program that is over ran at, before a change.
     * @param  SessionRequestReader  $sessionRequests  The coming sessions, which a list is filtered by.
     * @param  Demand  $demand  Whether a program needs a teacher or has unmet demand, which a list is filtered by.
     * @param  InstructorNeeds  $needs  Whether a program needs more instructors, which a list is filtered by.
     * @param  ProgramInstructorCheck  $instructors  The programs a person is on the list of instructors of, which a list is filtered by.
     * @param  RosterTypes  $rosterTypes  The roster types declared, which a program's is one of.
     * @param  RosterTypeColumn  $rosterTypeColumn  Whether a program keeps its roster type yet.
     * @param  RosterScopeColumn  $rosterScopeColumn  Whether a program keeps its roster scope yet.
     * @param  ProgramSessionChanges  $sessionChanges  Announces a change of the name or description to the classes that show it.
     * @param  PricingLevels  $levels  The pricing levels of every session of a program.
     * @param  RequestMemo  $memo  Keeps each program read by its row key for a request that only reads, so a page's several readers read it once.
     * @param  SessionDays  $days  The day a session of a program is held on, as a refusal names it.
     * @param  SessionTermsReader  $terms  Whether a program's sessions keep the materials fee and ask for reviews where it states none.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SettingsReader $settings,
        private AgeLineCheck $ageLines,
        private ClockInterface $clock,
        private CategoryRepository $categories,
        private SessionRecords $records,
        private SessionRequestReader $sessionRequests,
        private Demand $demand,
        private InstructorNeeds $needs,
        private ProgramInstructorCheck $instructors,
        private RosterTypes $rosterTypes,
        private RosterTypeColumn $rosterTypeColumn,
        private RosterScopeColumn $rosterScopeColumn,
        private ProgramSessionChanges $sessionChanges,
        private PricingLevels $levels,
        private RequestMemo $memo,
        private SessionDays $days,
        private SessionTermsReader $terms,
    ) {}

    /**
     * Make a program with its lines: a band given none starts from its default line (AGE-3). Its classes ask
     * their attendees for a review from the start, until its change turns that off (EVT-47).
     *
     * @param  NewProgram  $program  Its facts.
     * @param  ?SessionAccess  $access  What a session's registrations open, its places found; null for what a new arrangement starts with.
     * @return Program|Refusal A refusal: `currencyRefused` naming the price of a level that is in another
     *                         currency than the organization's; `invalidArgument` naming a level's name missing
     *                         where it has several, or given twice; `ageBandUnknown` for a line of an age that starts no band;
     *                         `invalidArgument` naming `seats` where the program and a level both have a number;
     *                         `unknownReference` naming `categoryIds` for a category not on record or retired,
     *                         or `rosterType` for a roster type that is not declared.
     */
    public function create(NewProgram $program, ?SessionAccess $access = null): Program|Refusal
    {
        $undeclared = $this->rosterTypeRefusal($program->rosterType);
        if ($undeclared !== null) {
            return $undeclared;
        }
        $categoryKeys = $this->categoryKeys($program->categoryIds, []);
        if ($categoryKeys instanceof Refusal) {
            return $categoryKeys;
        }
        $refusal = PricingLevels::refusal($program->pricingLevels, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)) ?? $this->levels->unknownRefusal(null, $program->pricingLevels)
            ?? PricingLevels::bothLimitsRefusal($program->seats, $program->pricingLevels);
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $this->ageLines->check($program->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }
        $lines = $this->ageLines->startingFrom($lines);

        $access ??= SessionAccess::starting();

        return $this->connections->connection()->transaction(function () use ($program, $lines, $categoryKeys, $access): Program {
            $record = new Program([
                'type' => $program->type,
                'name' => $program->name,
                'description' => $program->description,
                'length_seconds' => $program->lengthSeconds,
                'seats' => $program->seats,
                'pricing_level_change_seconds_before' => $program->pricingLevelChangeAllowed ? $program->pricingLevelChangeSecondsBefore : null,
                'pricing_level_change_allowed' => $program->pricingLevelChangeAllowed,
                'keeps_materials_fee' => $program->keepsMaterialsFee,
                'reviews_asked' => $program->type === ProgramType::ClassProgram ? $program->reviewsAsked : false,
                'agreements_asked' => $program->type === ProgramType::ClassProgram || $program->agreementsAsked,
                'registration' => $program->registration,
                'cancel_seconds_before' => $program->terms->cancelSecondsBefore,
                'cancellation_fee_percent' => $program->terms->cancellationFeePercent,
                'registration_closes_seconds_before' => $program->terms->registrationClosesSecondsBefore,
                'audience' => $program->audience,
                ...self::accessColumns($access),
                ...($this->rosterTypeColumn->isThere() ? ['roster_type' => $program->rosterType] : []),
                ...($this->rosterScopeColumn->isThere() ? ['roster_scope' => $program->rosterScope] : []),
            ]);
            $record->save();
            $this->levels->write($record->id, $program->pricingLevels);
            $this->setLines($record, $lines);
            $this->setCategories($record, $categoryKeys);
            $this->setAccessPlaces($record, $access);

            return $record;
        });
    }

    /**
     * Change a program: each fact sent, and nothing else. A change that changes nothing writes nothing. Each
     * class of it that is over or canceled first records what it ran at, so that no change reaches it. A
     * change of its name or description, which every session of it shows, announces `session.changed` naming
     * `title` or `description` for each session of it still shown ({@see ProgramSessionChanges}), inside the
     * change.
     *
     * @param  Program  $program  The program, retired or not; it is given the stored values after the change.
     * @param  ProgramChange  $change  What changes.
     * @param  ?SessionAccess  $access  What a session's registrations open from now, whole, its places found; null where not sent.
     * @return Program|Refusal A refusal: `currencyRefused` naming the price of a level that is in another
     *                         currency than the organization's; `invalidArgument` naming a level's name missing
     *                         where it has several, or given twice; `unknownReference` naming a level's id
     *                         that is not one of the program's; `ageBandUnknown` for a line of an age that starts no band;
     *                         `unknownReference` naming `categoryIds` for a category not on record, or
     *                         retired and not the program's already; `sessionIncomplete` naming
     *                         a level's `memberPrice`, or `nonmemberPrice` on a program for everyone, missing while a
     *                         published class of it that is not over takes registrations here;
     *                         `unknownReference` naming `rosterType` for a roster type that is not declared;
     *                         `programHasRegistrations` naming `registration` set to none while a published
     *                         session of it that is not over holds a registration that is not canceled.
     */
    public function change(Program $program, ProgramChange $change, ?SessionAccess $access = null): Program|Refusal
    {
        $undeclared = $change->rosterType === null ? null : $this->rosterTypeRefusal($change->rosterType);
        if ($undeclared !== null) {
            return $undeclared;
        }
        $categoryKeys = $change->categoryIds === null ? null : $this->categoryKeys($change->categoryIds, $this->categoryKeysOf([$program])[$program->id]);
        if ($categoryKeys instanceof Refusal) {
            return $categoryKeys;
        }
        $refusal = $change->pricingLevels === null ? null : PricingLevels::refusal($change->pricingLevels, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $change->ageLines === null ? null : $this->ageLines->check($change->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }

        return $this->connections->connection()->transaction(function () use ($program, $change, $lines, $categoryKeys, $access): Program|Refusal {
            $stored = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            $this->records->recordOverOf($this->getDetails([$stored])[$stored->id]);
            $needed = $this->registrationsHeld($stored, $change)
                ?? $this->neededPriceCleared($stored, $change)
                ?? PricingLevels::bothLimitsRefusal($change->seatsSent ? $change->seats : $stored->seats, $change->pricingLevels ?? array_values(array_filter($this->levels->ofPrograms([$stored->id])[$stored->id], static fn (PricingLevelDetails $level): bool => ! $level->retired)));
            if ($needed !== null) {
                return $needed;
            }
            $columns = array_filter(['name' => $change->name, 'description' => $change->description], static fn (?string $value): bool => $value !== null);
            if ($change->pricingLevels !== null) {
                $unknown = $this->levels->unknownRefusal($stored->id, $change->pricingLevels);
                if ($unknown !== null) {
                    return $unknown;
                }
                $this->levels->write($stored->id, $change->pricingLevels);
            }
            if ($change->lengthSecondsSent) {
                $columns['length_seconds'] = $change->lengthSeconds;
            }
            if ($change->seatsSent) {
                $columns['seats'] = $change->seats;
            }
            // Seconds sent allow a change; a change not allowed states none (EVT-44).
            if ($change->pricingLevelChangeSecondsBeforeSent) {
                $columns['pricing_level_change_seconds_before'] = $change->pricingLevelChangeSecondsBefore;
                if ($change->pricingLevelChangeSecondsBefore !== null) {
                    $columns['pricing_level_change_allowed'] = true;
                }
            }
            if ($change->pricingLevelChangeAllowed !== null) {
                $columns['pricing_level_change_allowed'] = $change->pricingLevelChangeAllowed;
                if (! $change->pricingLevelChangeAllowed) {
                    $columns['pricing_level_change_seconds_before'] = null;
                }
            }
            if ($change->keepsMaterialsFeeSent) {
                $columns['keeps_materials_fee'] = $change->keepsMaterialsFee;
            }
            // The terms its classes start with: a class made from now copies them, and each class already
            // made keeps its own (EVT-1, EVT-7).
            $terms = $change->terms;
            foreach ([
                'cancel_seconds_before' => [StatedTerms::CANCEL_SECONDS, $terms->cancelSecondsBefore],
                'cancellation_fee_percent' => [StatedTerms::CANCELLATION_FEE, $terms->cancellationFeePercent],
                'registration_closes_seconds_before' => [StatedTerms::CLOSES_SECONDS, $terms->registrationClosesSecondsBefore],
            ] as $column => [$field, $value]) {
                if ($terms->has($field)) {
                    $columns[$column] = $value;
                }
            }
            if ($change->audience !== null) {
                $columns['audience'] = $change->audience;
            }
            if ($change->reviewsAskedSent) {
                $columns['reviews_asked'] = $change->reviewsAsked;
            }
            if ($change->agreementsAsked !== null) {
                $columns['agreements_asked'] = $change->agreementsAsked;
            }
            if ($change->registration !== null) {
                $columns['registration'] = $change->registration;
            }
            if ($change->rosterType !== null && $this->rosterTypeColumn->isThere()) {
                $columns['roster_type'] = $change->rosterType;
            }
            if ($change->rosterScope !== null && $this->rosterScopeColumn->isThere()) {
                $columns['roster_scope'] = $change->rosterScope;
            }
            if ($access !== null) {
                $columns = [...$columns, ...self::accessColumns($access)];
            }
            $stored->fill($columns);
            $shown = array_keys(array_filter([ProgramSessionChanges::TITLE => $stored->isDirty('name'), ProgramSessionChanges::DESCRIPTION => $stored->isDirty('description')]));
            if ($stored->isDirty()) {
                $stored->save();
            }
            $this->sessionChanges->announce($stored, $shown);
            if ($lines !== null) {
                $this->setLines($stored, $lines);
            }
            if ($categoryKeys !== null) {
                $this->setCategories($stored, $categoryKeys);
            }
            if ($access !== null) {
                $this->setAccessPlaces($stored, $access);
            }
            $program->setRawAttributes($stored->getAttributes(), true);

            return $program;
        });
    }

    /**
     * Why a program may not take a roster type: no part declares it.
     *
     * @param  string  $key  The key sent.
     * @return ?Refusal A refusal with code `unknownReference` naming `rosterType`; null where the key is declared.
     */
    private function rosterTypeRefusal(string $key): ?Refusal
    {
        return $this->rosterTypes->isDeclared($key) ? null : new Refusal(RefusalCode::UnknownReference, 'That is not a roster type of this system.', 'rosterType names no roster type that is declared: read listRosterTypes.', ['rosterType' => 'It is not a roster type of this system.']);
    }

    /**
     * Why a change may not stop people registering: a published session of the program, not canceled and
     * not over, holds a registration that is not canceled (EVT-28). The first such session, soonest first,
     * is named by its day.
     *
     * @param  Program  $stored  The program, locked.
     * @param  ProgramChange  $change  What changes.
     * @return ?Refusal A refusal with code `programHasRegistrations` naming `registration`; null where the change keeps registration or no coming session holds one.
     */
    private function registrationsHeld(Program $stored, ProgramChange $change): ?Refusal
    {
        if ($change->registration !== SessionRegistration::None || $stored->registration === SessionRegistration::None) {
            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        $held = Session::query()->where('program_id', $stored->id)->whereNotNull('published_at')->whereNull('canceled_at')
            ->where('ends_at', '>', $now)
            ->whereExists(static function (QueryBuilder $registrations): void {
                $registrations->selectRaw('1')->from('registrations')->whereColumn('registrations.session_id', 'sessions.id')->whereNull('registrations.canceled_at');
            })
            ->orderBy('starts_at')->orderBy('id')
            ->first();
        if ($held === null) {
            return null;
        }
        $day = $this->days->local($held->starts_at)->format('l, F j');

        return new Refusal(RefusalCode::ProgramHasRegistrations, "People are registered for this program's session on {$day}, so it still takes registrations. Cancel their registrations first.", "Session {$held->public_id}, published and not over, holds registrations that are not canceled.", ['registration' => "People are registered for the session on {$day}."]);
    }

    /**
     * Why a change may not clear a price: a published session of the program that is not over takes
     * registrations here, so each level it offers needs a member's price and, on a program for everyone, a
     * nonmember's.
     *
     * @param  Program  $stored  The program, locked.
     * @param  ProgramChange  $change  What changes.
     * @return ?Refusal A refusal with code `sessionIncomplete` naming each price of a level; null where none is cleared that a class needs.
     */
    private function neededPriceCleared(Program $stored, ProgramChange $change): ?Refusal
    {
        $cleared = [];
        $everyone = ($change->audience ?? $stored->audience) === ProgramAudience::Everyone;
        foreach ($change->pricingLevels ?? [] as $place => $level) {
            if ($level->memberPrice === null) {
                $cleared[] = PricingLevels::FIELD.".{$place}.memberPrice";
            }
            if ($everyone && $level->nonmemberPrice === null) {
                $cleared[] = PricingLevels::FIELD.".{$place}.nonmemberPrice";
            }
        }
        if ($cleared === [] || ($change->registration ?? $stored->registration) !== SessionRegistration::Here) {
            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        $taking = Session::query()->where('program_id', $stored->id)->whereNotNull('published_at')->whereNull('canceled_at')
            ->where('ends_at', '>', $now)
            ->exists();
        if (! $taking) {
            return null;
        }
        $words = 'A published class of this program takes registrations. Give zero where it is free.';

        return new Refusal(RefusalCode::SessionIncomplete, 'A published class of this program takes registrations, so it keeps its prices.', 'A price was cleared that a published class of the program, not over, needs: '.implode(', ', $cleared).'.', array_fill_keys($cleared, $words));
    }

    /**
     * Retire a program: it is offered to no new session and listed no more, and is kept for the sessions that
     * name it. A program retired already is left as it is.
     *
     * @param  Program  $program  The program; it is given the stored values after.
     */
    public function retire(Program $program): Program
    {
        return $this->connections->connection()->transaction(function () use ($program): Program {
            $stored = Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $program->setRawAttributes($stored->getAttributes(), true);

            return $program;
        });
    }

    /**
     * A program's record by its public id, retired or not, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function record(string $publicId): ?Program
    {
        return Program::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the programs not retired, or of the retired ones alone, in the order asked, filtered in the query, so a page is whole
     * whatever it leaves out (EVT-17, API-5, ADM-1).
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<ProgramAudience>  $audiences  Only the programs for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the programs with a session coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the programs that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $unmetDemand  Only the programs with unmet demand, or only those without; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the programs that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the programs on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name (ADM-1).
     * @param  ProgramSort  $sort  The order (ADM-1).
     * @param  bool  $retired  Only the programs retired, which only a caller who reads every program is given; false for those not retired.
     * @param  ?int  $categoryKey  Only the programs that name the category of this row key; null for any (EVT-29).
     * @param  ?ProgramType  $type  Only the programs of this type; null for both (EVT-1).
     * @param  ?bool  $hasDemand  Only the programs with any demand, or only those with none; null for both (EVT-20).
     * @param  ?int  $instructorCertificationKey  Only the programs whose instructors hold the certification of this row key; null for any (CERT-11).
     * @param  ?int  $documentKey  Only the programs that carry the document of this row key; null for any (CNT-7).
     * @return Page<Program>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give,
     *                               one of another order's among them.
     */
    public function page(PageRequest $page, ?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $unmetDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], ProgramSort $sort = ProgramSort::Name, bool $retired = false, ?int $categoryKey = null, ?ProgramType $type = null, ?bool $hasDemand = null, ?int $instructorCertificationKey = null, ?int $documentKey = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($audiences, $scheduled, $needsTeacher, $unmetDemand, $needsMoreInstructors, $instructorKey, $words, $sort, $retired, $categoryKey, $type, $hasDemand, $instructorCertificationKey, $documentKey);

        /** @var Page<Program>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The query of every program that the list's filters keep, those not retired or the retired ones alone, in the order asked and then by
     * row key, so the order is total. The list pages it, and the programs' report reads its rows through it
     * (REP-3), and a program's place in it is read through it, so a view of the list and
     * stepping through it keep to what the list does. Its order is {@see ordered()}'s.
     *
     * @param  ?list<ProgramAudience>  $audiences  Only the programs for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the programs with a session coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the programs that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $unmetDemand  Only the programs with unmet demand, or only those without; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the programs that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the programs on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name (ADM-1).
     * @param  ProgramSort  $sort  The order (ADM-1).
     * @param  bool  $retired  Only the programs retired; false for those not retired. A retired program is given only to
     *                         a caller who reads every program, so for one kept to audiences it keeps none.
     * @param  ?int  $categoryKey  Only the programs that name the category of this row key; null for any (EVT-29).
     * @param  ?ProgramType  $type  Only the programs of this type; null for both (EVT-1).
     * @param  ?bool  $hasDemand  Only the programs with any demand, or only those with none; null for both (EVT-20).
     * @param  ?int  $instructorCertificationKey  Only the programs whose instructors hold the certification of this row key; null for any (CERT-11).
     * @param  ?int  $documentKey  Only the programs that carry the document of this row key; null for any (CNT-7).
     * @return Builder<Program>
     */
    public function listQuery(?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $unmetDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], ProgramSort $sort = ProgramSort::Name, bool $retired = false, ?int $categoryKey = null, ?ProgramType $type = null, ?bool $hasDemand = null, ?int $instructorCertificationKey = null, ?int $documentKey = null): Builder
    {
        $query = $retired ? Program::query()->whereNotNull('programs.retired_at') : Program::query()->whereNull('programs.retired_at');
        if ($retired && $audiences !== null) {
            $query->whereRaw('false');
        }
        foreach ($words as $word) {
            $query->where('programs.name', 'ilike', '%'.addcslashes($word, '\\%_').'%');
        }
        if ($audiences !== null) {
            $query->whereIn('audience', array_map(static fn (ProgramAudience $audience): string => $audience->value, $audiences));
        }
        if ($scheduled !== null) {
            $coming = $this->sessionRequests->comingSessions()->whereColumn('sessions.program_id', 'programs.id');
            $scheduled ? $query->whereExists($coming->toBase()) : $query->whereNotExists($coming->toBase());
        }
        $this->demand->narrow($query, $needsTeacher, $unmetDemand, $hasDemand);
        $this->needs->narrow($query, $needsMoreInstructors);
        if ($instructorKey !== null) {
            $this->instructors->narrowToListedOn($query, $instructorKey);
        }
        if ($categoryKey !== null) {
            $query->whereExists(ProgramCategory::query()->whereColumn('program_categories.program_id', 'programs.id')->where('program_categories.category_id', $categoryKey)->toBase());
        }
        if ($type !== null) {
            $query->where('programs.type', $type->value);
        }
        if ($instructorCertificationKey !== null) {
            $query->where('programs.instructor_certification_id', $instructorCertificationKey);
        }
        if ($documentKey !== null) {
            $query->whereExists(ProgramDocument::query()->whereColumn('program_documents.program_id', 'programs.id')->where('program_documents.document_id', $documentKey)->toBase());
        }

        return $this->ordered($query, $sort);
    }

    /**
     * Where a program stands in the list of programs (ADM-1): the programs before and after it under the
     * list's own filters and order, its place and the total, as {@see listQuery()} lists them, so nothing is
     * filtered after the rows are read. A program the list's filters leave out, a retired one among them,
     * keeps its place by its own values of the order.
     *
     * @param  Program  $program  The program.
     * @param  ?list<ProgramAudience>  $audiences  Only the programs for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the programs with a session coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the programs that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $unmetDemand  Only the programs with unmet demand, or only those without; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the programs that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the programs on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  ProgramSort  $sort  The order.
     * @param  bool  $retired  Only the programs retired; false for those not retired.
     * @param  ?int  $categoryKey  Only the programs that name the category of this row key; null for any.
     * @param  ?ProgramType  $type  Only the programs of this type; null for both.
     * @param  ?bool  $hasDemand  Only the programs with any demand, or only those with none; null for both.
     * @param  ?int  $instructorCertificationKey  Only the programs whose instructors hold the certification of this row key; null for any.
     * @param  ?int  $documentKey  Only the programs that carry the document of this row key; null for any.
     * @return Neighbors<Program>
     */
    public function neighbors(Program $program, ?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $unmetDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], ProgramSort $sort = ProgramSort::Name, bool $retired = false, ?int $categoryKey = null, ?ProgramType $type = null, ?bool $hasDemand = null, ?int $instructorCertificationKey = null, ?int $documentKey = null): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($audiences, $scheduled, $needsTeacher, $unmetDemand, $needsMoreInstructors, $instructorKey, $words, $sort, $retired, $categoryKey, $type, $hasDemand, $instructorCertificationKey, $documentKey);
        $row = $this->ordered(Program::query()->where('programs.id', $program->id), $sort)->firstOrFail();

        /** @var Neighbors<Program> */
        return $this->pager->neighbors($query, $row);
    }

    /**
     * A query of programs in the order asked and then by row key, so the order is total.
     *
     * An order by the last session (ADM-1) joins one derived table: the start of each program's last session
     * that has started, as {@see SessionRequestReader::startedSessions()} reads them, a program with none
     * standing at the earliest moment there is. It reads every session on record once, so its cost grows with
     * the sessions ever held and not with the page; an order by name adds nothing.
     *
     * @param  Builder<Program>  $query  The programs, filtered.
     * @param  ProgramSort  $sort  The order.
     * @return Builder<Program>
     */
    private function ordered(Builder $query, ProgramSort $sort): Builder
    {
        if ($sort->byLastSession()) {
            $lastStarts = $this->sessionRequests->startedSessions()->toBase()->select('sessions.program_id')
                ->selectRaw('max(sessions.starts_at) AS last_start')->groupBy('sessions.program_id');
            $query->select('programs.*')->leftJoinSub($lastStarts, 'last_classes', 'last_classes.program_id', '=', 'programs.id')
                ->selectRaw("COALESCE(last_classes.last_start, '-infinity'::timestamptz) AS last_class_order");
            $query = Program::query()->fromSub($query, 'programs');
        }
        $direction = $sort->isDescending() ? 'desc' : 'asc';
        [$column, $row] = $sort->columns();

        return $query->orderBy($column, $direction)->orderBy($row, $direction);
    }

    /**
     * The lines set on each program.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, AgeLines> By the programs' row keys; a program with no line has an empty set.
     */
    public function linesOf(array $programs): array
    {
        $lines = [];
        foreach ($programs as $program) {
            $lines[$program->id] = [];
        }
        if ($lines === []) {
            return [];
        }
        foreach (ProgramAgeLine::query()->whereIn('program_id', array_keys($lines))->orderBy('from_age')->get()->all() as $row) {
            $lines[$row->program_id][$row->from_age] = $row->line;
        }

        return array_map(static fn (array $set): AgeLines => new AgeLines($set), $lines);
    }

    /**
     * What each program's classes' registrations open, as a usual arrangement: its places read in two
     * statements for all the programs.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, SessionAccess> By the programs' row keys.
     */
    public function accessOf(array $programs): array
    {
        $areas = [];
        $tools = [];
        foreach ($programs as $program) {
            $areas[$program->id] = [];
            $tools[$program->id] = [];
        }
        if ($areas === []) {
            return [];
        }
        $unlocks = [];
        foreach (ProgramAccessArea::query()->whereIn('program_id', array_keys($areas))->orderBy('id')->get()->all() as $row) {
            $areas[$row->program_id][] = $row->area_id;
            if ($row->unlock_seconds !== null) {
                $unlocks[$row->program_id][$row->area_id] = $row->unlock_seconds;
            }
        }
        $toolUnlocks = [];
        foreach (ProgramAccessTool::query()->whereIn('program_id', array_keys($tools))->orderBy('id')->get()->all() as $row) {
            $tools[$row->program_id][$row->tool_id] = $row->instructor_first;
            if ($row->unlock_seconds !== null) {
                $toolUnlocks[$row->program_id][$row->tool_id] = $row->unlock_seconds;
            }
        }
        $access = [];
        foreach ($programs as $program) {
            $access[$program->id] = new SessionAccess($areas[$program->id], $tools[$program->id], $program->access_starts_before_seconds, $program->access_ends_after_seconds, $program->instructor_first_at_outside_doors, $unlocks[$program->id] ?? [], $toolUnlocks[$program->id] ?? []);
        }

        return $access;
    }

    /**
     * The row keys of the categories each program names, in the order they were named.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, list<int>> By the programs' row keys; a program with none has an empty list.
     */
    public function categoryKeysOf(array $programs): array
    {
        $keys = [];
        foreach ($programs as $program) {
            $keys[$program->id] = [];
        }
        if ($keys === []) {
            return [];
        }
        foreach (ProgramCategory::query()->whereIn('program_id', array_keys($keys))->orderBy('id')->get()->all() as $link) {
            $keys[$link->program_id][] = $link->category_id;
        }

        return $keys;
    }

    /**
     * The public ids of the categories a program names, in the order they were named.
     *
     * @param  Program  $program  The program.
     * @return list<string>
     */
    public function categoryIdsOf(Program $program): array
    {
        $categories = $this->categories->getByKeys($this->categoryKeysOf([$program])[$program->id]);

        return array_values(array_map(static fn (CategoryDetails $category): string => $category->id, $categories));
    }

    /**
     * The program an id names, retired or not; null only for an id that names no program.
     *
     * @param  string  $programId  The public id.
     */
    #[\Override]
    public function find(string $programId): ?ProgramDetails
    {
        $program = $this->record($programId);

        return $program === null ? null : $this->getDetails([$program])[$program->id];
    }

    /**
     * The programs of the row keys given, retired ones included, by key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ProgramDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $this->memo->many(self::class.'::byKeys', $keys, fn (array $missing): array => $this->getDetails(array_values(Program::query()->whereKey($missing)->orderBy('id')->get()->all())));
    }

    /**
     * The name of every program in use, not retired, by its public id, found in one statement.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function listNamesInUse(): array
    {
        $names = [];
        foreach (Program::query()->whereNull('retired_at')->orderBy('id')->get(['public_id', 'name']) as $program) {
            $names[$program->public_id] = $program->name;
        }

        return $names;
    }

    /**
     * The terms a program's classes start with, as it states them.
     *
     * @param  Program  $program  The program.
     */
    public static function termsOf(Program $program): StatedTerms
    {
        return new StatedTerms($program->cancel_seconds_before, $program->cancellation_fee_percent, $program->registration_closes_seconds_before);
    }

    /**
     * What each program holds, as another part reads it.
     *
     * @param  list<Program>  $programs  The programs.
     * @return array<int, ProgramDetails> By row key.
     */
    private function getDetails(array $programs): array
    {
        $lines = $this->linesOf($programs);
        $categoryKeys = $this->categoryKeysOf($programs);
        $access = $this->accessOf($programs);
        $levels = $this->levels->ofPrograms(array_map(static fn (Program $program): int => $program->id, $programs));
        $details = [];
        foreach ($programs as $program) {
            $details[$program->id] = new ProgramDetails(
                $program->id,
                $program->public_id,
                $program->name,
                $program->description,
                $levels[$program->id],
                $program->length_seconds,
                $program->seats,
                new WhoCanCome($program->audience, $lines[$program->id]),
                $categoryKeys[$program->id],
                $program->retired_at !== null,
                $access[$program->id],
                $program->type,
                $program->roster_type,
                $program->pricing_level_change_seconds_before,
                $this->terms->keepsMaterialsFee($program->keeps_materials_fee),
                self::termsOf($program),
                $program->pricing_level_change_allowed,
                $program->agreements_asked,
                $program->registration,
                $program->type === ProgramType::ClassProgram && $this->terms->reviewsAsked($program->reviews_asked),
            );
        }

        return $details;
    }

    /**
     * Set a program's lines whole: each band given its line, and each other band's row removed, so that it
     * reads alone. A line that does not change is not written.
     *
     * @param  Program  $program  The program, saved.
     * @param  AgeLines  $lines  The lines it has from now.
     */
    private function setLines(Program $program, AgeLines $lines): void
    {
        $given = $lines->all();
        foreach (ProgramAgeLine::query()->where('program_id', $program->id)->lockForUpdate()->get()->all() as $row) {
            $line = $given[$row->from_age] ?? null;
            unset($given[$row->from_age]);
            if ($line === null) {
                $row->delete();

                continue;
            }
            $row->line = $line;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($given as $fromAge => $line) {
            (new ProgramAgeLine(['program_id' => $program->id, 'from_age' => $fromAge, 'line' => $line]))->save();
        }
    }

    /**
     * Set a program's categories whole: each named given a row, and each other's row removed.
     *
     * @param  Program  $program  The program, saved.
     * @param  list<int>  $keys  The row keys of the categories it names from now.
     */
    private function setCategories(Program $program, array $keys): void
    {
        $had = [];
        foreach (ProgramCategory::query()->where('program_id', $program->id)->lockForUpdate()->get()->all() as $link) {
            if (! in_array($link->category_id, $keys, true)) {
                $link->delete();

                continue;
            }
            $had[] = $link->category_id;
        }
        foreach ($keys as $key) {
            if (! in_array($key, $had, true)) {
                (new ProgramCategory(['program_id' => $program->id, 'category_id' => $key]))->save();
            }
        }
    }

    /**
     * Set the places a program's classes' registrations open whole: each named given a row, an area's row
     * given how long its door is kept unlocked, a tool's row given whether it waits, and each other's row
     * removed. A row that does not change is not written.
     *
     * @param  Program  $program  The program, saved.
     * @param  SessionAccess  $access  What they open from now.
     */
    private function setAccessPlaces(Program $program, SessionAccess $access): void
    {
        $hadAreas = [];
        foreach (ProgramAccessArea::query()->where('program_id', $program->id)->lockForUpdate()->get()->all() as $row) {
            if (! in_array($row->area_id, $access->areaKeys, true)) {
                $row->delete();

                continue;
            }
            $hadAreas[] = $row->area_id;
            $row->unlock_seconds = $access->unlockSeconds[$row->area_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($access->areaKeys as $key) {
            if (! in_array($key, $hadAreas, true)) {
                (new ProgramAccessArea(['program_id' => $program->id, 'area_id' => $key, 'unlock_seconds' => $access->unlockSeconds[$key] ?? null]))->save();
            }
        }
        $tools = $access->tools;
        foreach (ProgramAccessTool::query()->where('program_id', $program->id)->lockForUpdate()->get()->all() as $row) {
            if (! array_key_exists($row->tool_id, $tools)) {
                $row->delete();

                continue;
            }
            $row->instructor_first = $tools[$row->tool_id];
            $row->unlock_seconds = $access->toolUnlockSeconds[$row->tool_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
            unset($tools[$row->tool_id]);
        }
        foreach ($tools as $key => $instructorFirst) {
            (new ProgramAccessTool(['program_id' => $program->id, 'tool_id' => $key, 'instructor_first' => $instructorFirst, 'unlock_seconds' => $access->toolUnlockSeconds[$key] ?? null]))->save();
        }
    }

    /**
     * The three columns of what a program's classes' registrations open.
     *
     * @param  SessionAccess  $access  The arrangement.
     * @return array<string, int|bool>
     */
    private static function accessColumns(SessionAccess $access): array
    {
        return [
            'access_starts_before_seconds' => $access->startsBeforeSeconds,
            'access_ends_after_seconds' => $access->endsAfterSeconds,
            'instructor_first_at_outside_doors' => $access->instructorFirstAtOutsideDoors,
        ];
    }

    /**
     * The row keys of the categories named, each once, in the order named.
     *
     * @param  list<string>  $ids  The categories' public ids.
     * @param  list<int>  $current  The program's categories as they stand, which may be retired since.
     * @return list<int>|Refusal A refusal with code `unknownReference` naming `categoryIds` for a category
     *                           not on record, or retired and not among the program's.
     */
    private function categoryKeys(array $ids, array $current): array|Refusal
    {
        $keys = [];
        foreach ($ids as $id) {
            $category = $this->categories->find($id);
            if ($category === null || ($category->retired && ! in_array($category->key, $current, true))) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', 'categoryIds names nothing on record that is in use.', ['categoryIds' => 'No category in use has the id '.$id.'.']);
            }
            $keys[] = $category->key;
        }

        return array_values(array_unique($keys));
    }
}
