<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\Sessions\CategoryRepository;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Calendar\SessionNamed;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Programs\EditableField;
use App\Http\Resources\Programs\Program as ProgramResource;
use App\Http\Resources\Programs\ProgramPicture;
use App\Http\Resources\Programs\WhoCanCome;
use App\Http\Resources\Programs\WhoCanComeLine;
use App\Http\Resources\Reference;
use App\Http\Resources\Sessions\EffectiveTerms;
use App\Http\Resources\Sessions\PricingLevel;
use App\Models\Items\Item;
use App\Models\Programs\Program;
use App\Services\Demand\Demand;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Items\ListedItems;
use App\Services\Permissions\PersonMentions;
use App\Services\SessionRequests\LastSessions;
use App\Services\SessionRequests\NextSessions;
use App\Services\SessionRequests\ProgramAsks;
use App\Services\SessionReviews\SessionReviewResources;
use App\Services\Sessions\AgeLineCheck;
use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\SessionAccessPlaces;
use App\Services\Sessions\SessionTermsReader;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Documents\MarkdownText;
use App\Support\Files\PictureUrls;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SessionAccess;

/**
 * The answers of the programs operations: a program with its categories, and who can come with a line for
 * every age band as the bands are set now, a band with no line of its own reading alone, what its
 * classes' registrations open, and its certifications that the caller may see, the one its teachers hold
 * among them, its next session, and what it is to the caller's own person (EVT-17). A caller who holds
 * neither the permission to read nor to manage every program reads it as one who can come to it, and is
 * given what it grants and requires as a session of it names them to anyone (CERT-3, CERT-5). A page is read
 * together, one query for its lines, one for the fields each lets its instructors set, one for its categories, four for the places its classes open, two for
 * its certifications and two more for such a reader, two for its next sessions, one for its last sessions and
 * a few for the caller's requests, however many programs it holds. How many instructors each has is read only for a caller who
 * reads the instructors of every program: one statement for the holders of every program's certification
 * for its teachers, and whose mentions the caller is given, asked once for them all (CERT-11). The demand for each is worked out in one statement more, and
 * only for the programs the caller may be given it of: every one, to a caller who reads the demand for
 * every program, and those they teach to anyone else, which are read in one statement (EVT-20). How the
 * instructors of each are paid is read in one statement more (INS-3). Whether each needs more instructors
 * is worked out in one statement more, for every reader (EVT-41), and the programs on whose list of
 * instructors the caller's person is, with whether they are active for each, in two (CERT-11). Their open
 * instructor application for each, and whether they may apply, is read in two statements at most (EVT-41).
 * Their pictures are read in two statements more (EVT-38), and the documents each carries that the caller may
 * read in two more and one for each audience among them, every one to whoever manages programs (CNT-7, CNT-2). The
 * links each lists of its own are read in one statement more, for whoever manages programs alone (EVT-11).
 * Which of their lines are set apart in a tax class is read with their rows (PAY-67). To a caller nobody signed in, a
 * visitor, the fields that concern a program's instructors are left out (POR-8).
 */
final readonly class ProgramResources
{
    /**
     * @param  Programs  $programs  The lines set on each program.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  CategoryRepository  $categories  The categories' names.
     * @param  SessionAccessPlaces  $places  What each program's classes' registrations open, each place by its summary.
     * @param  ProgramCertifications  $certifications  What each grants, refreshes and requires, and the certification it names for its teachers.
     * @param  NextSessions  $next  Each one's next session.
     * @param  LastSessions  $last  Each one's last session.
     * @param  ProgramAsks  $asks  What each is to the caller's own person.
     * @param  Authorizer  $permissions  Whether the caller reads or manages every program, or reads the demand for every one.
     * @param  Demand  $demand  The demand for each.
     * @param  ProgramInstructorList  $instructors  The programs the caller teaches.
     * @param  PersonRepository  $people  The caller's person.
     * @param  PayArrangementReader  $pay  How the instructors of each are paid.
     * @param  InstructorNeeds  $needs  Whether each needs more instructors.
     * @param  ProgramInstructorCheck  $listed  The programs on whose list of instructors the caller's person is, and whether they are active for each.
     * @param  RosterTypes  $rosterTypes  Whether each one's roster type is declared.
     * @param  ProgramPictures  $pictures  Each one's picture.
     * @param  ProgramEditableFields  $editable  The fields each lets its instructors set.
     * @param  AttachedDocumentResources  $documents  The documents each carries.
     * @param  ProgramInstructors  $programInstructors  How many instructors each has.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  PricingLevels  $levels  Each one's pricing levels.
     * @param  ListedItems  $items  The Store items each lists.
     * @param  PictureUrls  $addresses  The URL of each one's picture.
     * @param  SessionReviewResources  $reviews  The approved pictures of each one's classes' reviews.
     * @param  ProgramLinks  $links  The links each lists of its own.
     * @param  SessionTermsReader  $terms  Each one's terms in force and whether its classes ask for reviews.
     */
    public function __construct(
        private Programs $programs,
        private AgeLineCheck $ageLines,
        private CategoryRepository $categories,
        private SessionAccessPlaces $places,
        private ProgramCertifications $certifications,
        private NextSessions $next,
        private LastSessions $last,
        private ProgramAsks $asks,
        private Authorizer $permissions,
        private Demand $demand,
        private ProgramInstructorList $instructors,
        private PersonRepository $people,
        private PayArrangementReader $pay,
        private InstructorNeeds $needs,
        private ProgramInstructorCheck $listed,
        private RosterTypes $rosterTypes,
        private ProgramPictures $pictures,
        private ProgramEditableFields $editable,
        private AttachedDocumentResources $documents,
        private ProgramInstructors $programInstructors,
        private PersonMentions $mentions,
        private PricingLevels $levels,
        private ListedItems $items,
        private PictureUrls $addresses,
        private SessionReviewResources $reviews,
        private ProgramLinks $links,
        private SessionTermsReader $terms,
    ) {}

    /**
     * The answers for programs, in the order given.
     *
     * @param  list<Program>  $programs  The programs.
     * @param  Caller  $caller  Who is calling, who is given the certifications they may see and what each program is to their own person.
     * @return list<ProgramResource>
     */
    public function programs(array $programs, Caller $caller): array
    {
        $certifications = $this->certifications->listsOf($programs, $caller);
        // A reader by the relationship is told what each grants and requires as a session of it names them to anyone.
        $keys = array_map(static fn (Program $program): int => $program->id, $programs);
        $everyProgram = $this->readsEveryProgram($caller);
        $visitor = $caller->signedInPersonId() === null && ! $everyProgram;
        $toAnyone = $everyProgram ? null : [$this->certifications->grantedOf($keys), $this->certifications->requiredOf($keys)];
        $lines = $this->programs->linesOf($programs);
        $editable = $this->editable->getListsByProgram($keys);
        $categoryKeys = $this->programs->categoryKeysOf($programs);
        $categories = $this->categories->getByKeys(array_values(array_unique(array_merge([], ...array_values($categoryKeys)))));
        $stored = $this->programs->accessOf($programs);
        $access = $this->places->getResources(array_map(static fn (Program $program): SessionAccess => $stored[$program->id], $programs));
        // A class and an event give their last and next session alike.
        $next = $this->next->of($programs);
        $last = $this->last->of($programs);
        $classKeys = array_map(static fn (Program $program): int => $program->id, array_values(array_filter($programs, static fn (Program $program): bool => $program->isClass())));
        // How many instructors each has counts only the people the caller may be shown by name, as the list of them does (CERT-11).
        $instructorsShown = $this->permissions->checkAllRecords($caller, Permission::EventsProgramInstructorView) === true;
        $instructorCounts = $instructorsShown ? $this->programInstructors->countsOf($programs, fn (array $people): array => $this->mentions->givenAmong($people, $caller)) : [];
        $needsMore = $this->needs->of($programs);
        // Asking for a session counts only a class's coming session, as asking does (EVT-17).
        $classComing = array_filter($next, static fn (int $key): bool => in_array($key, $classKeys, true), ARRAY_FILTER_USE_KEY);
        $yours = $this->asks->of($programs, $caller, $classComing, $this->instructing($programs, $caller));
        $taught = $this->demandShownFor($caller);
        $demand = $this->demand->of($taught === null ? $programs : array_values(array_filter($programs, static fn (Program $program): bool => in_array($program->id, $taught, true))));
        // What an instructor is paid is money's: a personal token its person narrowed shows it only where money is
        // among what it was narrowed to (API-18).
        $paysShown = TokenChoice::isGrantedInAreaOf($caller, Permission::MoneyPersonEarningView) && ($this->permissions->checkAllRecords($caller, Permission::MoneyPersonEarningView) === true
            || $this->permissions->checkAllRecords($caller, Permission::MoneyPayArrangementEdit) === true);
        $pay = $paysShown ? $this->pay->ofPrograms($programs) : [];
        // Which lines are set apart is the tax table's, shown to a caller who reads or keeps it (PAY-67).
        $taxShown = $this->permissions->checkAllRecords($caller, Permission::MoneyTaxTableView) === true
            || $this->permissions->checkAllRecords($caller, Permission::MoneyTaxClassEdit) === true;
        $pictures = $this->pictures->of($keys);
        $reviewPictures = $this->reviews->ofPrograms($programs);
        // A program's documents are those the caller may read; whoever manages programs sets the list, and is given it whole.
        $documents = $this->documents->ofPrograms($keys, $caller, $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) === true ? $keys : []);
        $levels = $this->levels->ofPrograms($keys);
        $items = $this->items->ofPrograms($keys);
        $managed = $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) === true;
        // A read gives the levels in force alone; a retired one is its list's, and the registration's that names it (EVT-43).
        $inForce = array_map(static fn (array $each): array => array_values(array_filter($each, static fn (PricingLevelDetails $level): bool => ! $level->retired)), $levels);
        // The links each lists of its own are given to whoever manages programs, who sets them, and to nobody else (EVT-11).
        $links = $managed ? $this->links->of($keys) : [];
        $resources = [];
        foreach ($programs as $index => $program) {
            $everyBand = [];
            foreach ($this->ageLines->forEveryBand($lines[$program->id]) as $bandLine) {
                $everyBand[] = WhoCanComeLine::of($bandLine['band'], $bandLine['line']);
            }
            $named = [];
            foreach ($categoryKeys[$program->id] ?? [] as $key) {
                if (isset($categories[$key])) {
                    $named[] = new SessionNamed($categories[$key]->id, $categories[$key]->name);
                }
            }
            $picture = isset($pictures[$program->id]) ? ProgramPicture::of($pictures[$program->id][0], $this->addresses->ofProgramPicture($program->public_id, $pictures[$program->id][0]->publicId())) : null;
            // Its roster type, its roster scope and the fields its instructors set concern its instructors, and a visitor is given none of them.
            $signedIn = ! $visitor;
            // An event holds nothing of a class's: its instructors, certifications, roster, pay and demand are left out (EVT-1).
            $class = $program->isClass();
            // A program read while the migration that adds its roster type is pending is the standard roster's.
            $rosterType = $program->roster_type ?? RosterTypes::STANDARD;
            $resources[] = new ProgramResource(
                $program->publicId(),
                $program->name,
                $program->type,
                $program->agreements_asked,
                $program->registration,
                $named,
                new WhoCanCome($program->audience, $everyBand),
                description: $program->description,
                descriptionText: MarkdownText::plain($program->description),
                pricingLevels: array_map(static fn (PricingLevelDetails $level): PricingLevel => PricingLevel::of($level), $inForce[$program->id]),
                lengthSeconds: $program->length_seconds,
                seats: $program->seats,
                access: $access[$index],
                rosterType: $signedIn && $class ? $rosterType : null,
                rosterTypeDeclared: $signedIn && $class ? $this->rosterTypes->isDeclared($rosterType) : null,
                rosterScope: $signedIn && $class ? $program->rosterScope() : null,
                instructorEditableFields: $signedIn && $class ? array_map(EditableField::of(...), $editable[$program->id] ?? []) : null,
                grantedCertifications: $class ? array_map(Reference::of(...), $toAnyone === null ? $certifications[$program->id]['granted'] : $toAnyone[0][$program->id] ?? []) : null,
                refreshedCertifications: $class ? array_map(Reference::of(...), $certifications[$program->id]['refreshed']) : null,
                requiredCertifications: $class ? array_map(Reference::of(...), $toAnyone === null ? $certifications[$program->id]['required'] : $toAnyone[1][$program->id] ?? []) : null,
                instructorCertification: ! $class || $certifications[$program->id]['teachers'] === null ? null : Reference::of($certifications[$program->id]['teachers']),
                needsMoreInstructors: $class ? $needsMore[$program->id] ?? false : null,
                instructorCount: $class ? $instructorCounts[$program->id] ?? null : null,
                lastSession: $last[$program->id] ?? null,
                nextSession: $next[$program->id] ?? null,
                yours: $yours[$program->id] ?? null,
                demand: $class ? $demand[$program->id] ?? null : null,
                payArrangement: $class ? $pay[$program->id] ?? null : null,
                retiredAt: $program->retired_at,
                createdAt: $program->created_at,
                updatedAt: $program->updated_at,
                picture: $picture,
                documents: $documents[$program->id] ?? [],
                links: $managed ? $links[$program->id] ?? [] : null,
                record: $everyProgram || $taught === null || $paysShown || $taxShown || $instructorsShown || in_array($program->id, $taught, true) ? $program : null,
                taxClasses: LineTypeTaxClass::setApart($inForce[$program->id]),
                pricingLevelChangeSecondsBefore: $program->pricing_level_change_seconds_before,
                pricingLevelChangeAllowed: $program->pricing_level_change_allowed,
                itemIds: array_map(static fn (Item $item): string => $item->public_id, $items[$program->id] ?? []),
                keepsMaterialsFee: $program->keeps_materials_fee,
                reviewsAsked: $signedIn ? $program->reviews_asked : null,
                effectiveReviewsAsked: $signedIn && $class ? $this->terms->reviewsAsked($program->reviews_asked) : null,
                sessionReviewPictures: $reviewPictures[$program->id] ?? [],
                effectiveTerms: EffectiveTerms::of($this->terms->inForce($program->registration_closes_seconds_before, $program->pricing_level_change_allowed, $program->pricing_level_change_seconds_before, $program->cancel_seconds_before, $program->cancellation_fee_percent, $program->keeps_materials_fee)),
                cancelSecondsBefore: $program->cancel_seconds_before,
                cancellationFeePercent: $program->cancellation_fee_percent,
                registrationClosesSecondsBefore: $program->registration_closes_seconds_before,
            );
        }

        return $resources;
    }

    /**
     * The answer for one program.
     *
     * @param  Program  $program  The program.
     * @param  Caller  $caller  Who is calling.
     */
    public function program(Program $program, Caller $caller): ProgramResource
    {
        return $this->programs([$program], $caller)[0];
    }

    /**
     * Whether the caller reads every program as an admin does: holds the permission to read or to manage
     * every program, and not only the programs they can come to.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function readsEveryProgram(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsProgramView) === true
            || $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) === true;
    }

    /**
     * The programs whose demand the caller may be given: null for every program, to a caller who reads the
     * demand for every one; otherwise the programs on whose list of instructors their person is, read in
     * one statement, so that the permission is asked of no other program.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?list<int> The programs' row keys.
     */
    private function demandShownFor(Caller $caller): ?array
    {
        if ($this->permissions->checkAllRecords($caller, Permission::EventsDemandView) === true) {
            return null;
        }
        $person = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $taught = $person === null ? [] : $this->instructors->listSchedulablePrograms($person->id);

        return $taught;
    }

    /**
     * The programs on whose list of instructors the caller's person is, retired ones included, each with
     * whether they are active for it, read in one statement after the person: none for a caller with no
     * person or no program.
     *
     * @param  list<Program>  $programs  The programs.
     * @param  Caller  $caller  Who is calling.
     * @return array<int, bool> By the programs' row keys.
     */
    private function instructing(array $programs, Caller $caller): array
    {
        $person = $caller->personId === null || $programs === [] ? null : $this->people->find($caller->personId->value);

        return $person === null ? [] : $this->listed->listedOnWithActive($person->id);
    }
}
