<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Programs\ProgramInclude;
use App\Enums\Programs\RosterScope;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Resources\Calendar\SessionNamed;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\InstructorPay\PayArrangement;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Http\Resources\SessionReviews\ProgramReviewPicture;
use App\Http\Resources\Sessions\EffectiveTerms;
use App\Http\Resources\Sessions\PricingLevel;
use App\Http\Resources\Sessions\SessionAccess;
use App\Models\Programs\Program as ProgramRecord;
use App\Services\Documents\AttachedDocuments;
use App\Services\Items\ListedItems;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramEditableFields;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Services\Sessions\PricingLevels;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A program, as the API gives it (EVT-1, EVT-5, AGE-4): what is taught.
 *
 * Its name, its description and its categories, who can come, whether the agreements of its place are asked,
 * its pricing levels, the length of a session and its seats hold for every session of it, read from here, so a
 * change holds for those on the calendar at once. A price of a level is null where the program gives none, and
 * zero where it is free; the length and the seats are left out where it gives none. What a session's
 * registrations open is taken when the session is made. Its certifications are three lists, each not deleted,
 * by name: what completing a session of it grants, what it refreshes, and what a person must hold before
 * registering for a session of it (CERT-1, CERT-5). An admin who reads or manages every program is given those
 * of each list they may see; a person who reads it as one who can come to it is given every one it grants and
 * requires, as a session of it names them to anyone, and those it refreshes that they may see. Its instructors
 * are the people who hold the certification it names for its teachers (CERT-11), and it needs more of them
 * while few are active (EVT-41), which every reader of the whole answer is given. How many instructors it has
 * is given to a caller who reads the instructors of every program, counting those on its list whom that caller
 * may be shown by name, so it tells of nobody hidden. A program is read by the admins who hold the permission
 * for every program, and by the people who can come to it (EVT-17), who are given its last session, its next
 * session and what it is to them, and not what a session's registrations open or the certification its
 * instructors hold, which an admin who manages every program is given too. Its demand, in numbers, is given
 * to an admin who reads the demand for every program and to a person who teaches it (EVT-20, REP-10). How the
 * instructors of its sessions are paid is given to a caller who sees money (INS-3). Its roster type, the page
 * its sessions' instructors use for each session's people, is given to every reader signed in, with whether
 * any part declares it: a key that is not declared is kept as stored, and its sessions use the standard
 * roster. Its roster scope, whom those instructors see, and the fields its instructors set are given to every
 * reader signed in too. The permission of a field shown with one is asked of the program itself, which the
 * answers name only to a caller who reads every program, the demand for every program, the instructors of
 * every program or the pay of instructors, or who is on its list of instructors, so for anyone else such a
 * field is left out without asking. Its picture, which every session of it shows as its own, is given to every
 * reader as the URL of its read, and is left out where it has none. The documents it carries, such as a
 * handout of its sessions, are given in its order, those the caller may read, and every one to whoever
 * manages programs (CNT-7, CNT-2). The links it lists of its own are given to whoever manages programs, who
 * sets them, and to nobody else (EVT-11). Which of its lines every session of it sets apart in a tax class of
 * their own is given to a caller who reads the tax table (PAY-67). A caller nobody signed in, a visitor,
 * reads any program not retired as anyone signed in does, a program for members too, but for what concerns
 * its instructors alone: its roster type, its roster scope and the fields its instructors set are left out
 * (POR-8, EVT-17). A program of type event is given none of what a class alone holds, whoever reads it: its
 * certifications, its instructors and their count, whether it needs more, its roster type and scope, the
 * fields its instructors set, its pay arrangement and its demand are left out (EVT-1).
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router basics', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'description' => "Learn to set up and run the CNC router safely.\n", 'descriptionText' => 'Learn to set up and run the CNC router safely.', 'needsMoreInstructors' => false, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'itemIds' => [], 'lengthSeconds' => 10800, 'seats' => 8, 'rosterScope' => 'registered', 'instructorCount' => 3, 'pricingLevelChangeSecondsBefore' => 86400, 'pricingLevelChangeAllowed' => true, 'keepsMaterialsFee' => true, 'reviewsAsked' => true, 'effectiveReviewsAsked' => true, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 50, 'registrationClosesSecondsBefore' => 0, 'includable' => ['sessions'], 'includeWaiting' => []])]
final readonly class Program implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The program's id.
     * @param  string  $name  What it is called.
     * @param  ProgramType  $type  Whether it is a class or an event, set when it is made and never changed.
     * @param  bool  $agreementsAsked  Whether its sessions ask the agreements required for classes and events and those of their place; always for a class.
     * @param  SessionRegistration  $registration  How a person comes to every session of it: here, where they register here, or none, where they just come and it is free (EVT-28).
     * @param  list<SessionNamed>  $categories  The categories every session of it is listed under, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come to every session of it.
     * @param  string  $description  Its description, written in Markdown as a document's text is (CNT-7), every
     *                               line ended by a line feed.
     * @param  string  $descriptionText  Its description as plain text, for a place that takes no Markdown: each block on a line of its own, the marks removed and a link's text kept; empty where the description is.
     * @param  list<PricingLevel>  $pricingLevels  The pricing levels of every session of it, in order, each with its prices before tax and any discount (EVT-43), those in force alone: a retired level is read through the registration that names it, and in listProgramPricingLevels.
     * @param  ?list<Reference>  $grantedCertifications  The certifications completing a session of it grants, by name. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?list<Reference>  $refreshedCertifications  The certifications it refreshes, by name; set on each certification. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?list<Reference>  $requiredCertifications  The certifications a person must hold, current or due for renewal, before registering for a session of it, by name. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?bool  $needsMoreInstructors  Whether it needs more instructors: it is not retired, and the people active for it number the setting `needsMoreInstructorsThreshold` or fewer (EVT-41). Left out for a program of type event, which holds none (EVT-1).
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<DocumentSummary>  $documents  The documents it carries that the caller may read, in the order they are shown; every one to whoever manages programs, since they set the list (CNT-7, CNT-2). None where it carries none, as a program starts.
     * @param  list<string>  $itemIds  The ids of the Store items every session of it lists, in the order they are shown, those the Store does not show among them; none where it lists none, as a program starts (EVT-45). listItems kept to it answers them.
     * @param  list<ProgramReviewPicture>  $sessionReviewPictures  The approved pictures of its sessions' reviews, the newest first, at most 24, each at the URL of `readProgramReviewPicture` with the session it was taken at (EVT-47, POR-8); empty where it has none.
     * @param  EffectiveTerms  $effectiveTerms  The terms for registering and canceling in force on its sessions, worked out at each answer from what it states and the organization's settings, so a client draws what applies without reading a setting (EVT-7, EVT-44, P6). A new session of it starts with these deadlines and fee as its own.
     * @param  ?int  $lengthSeconds  The length of a new session of it, in seconds, which a session sent with
     *                               no end takes; left out for not set.
     * @param  ?int  $seats  The seats of every session of it, counting the people who attend and never an
     *                       instructor; left out for no limit.
     * @param  ?SessionAccess  $access  What a session's registrations open: a usual arrangement, which a session takes when it is made; given only to a caller who holds the permission to read or to manage every program.
     * @param  ?string  $rosterType  The key of the roster type its sessions' instructors use, as stored, one of those listRosterTypes gives where it is declared. Given to a caller signed in, and to one who reads every program. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?bool  $rosterTypeDeclared  Whether that roster type is declared now; where it is not, its sessions use the standard roster. Given with rosterType, and left out with it.
     * @param  ?RosterScope  $rosterScope  Whom its sessions' instructors see: `registered`, the people registered for the sessions they teach; `notCompleted`, with them every member in good standing who has not completed it, for an instructor on its list of instructors. As stored: where the program grants no certification, its instructors see as for `registered`. Given with rosterType, and left out with it.
     * @param  ?list<EditableField>  $instructorEditableFields  The fields of a person its sessions' instructors may set for their students, in the order they are shown; none where it lists none, as a program starts. Given with rosterType, and left out with it.
     * @param  ?Reference  $instructorCertification  The certification its instructors hold, made with its first instructor; left out until then (CERT-11); given only to a caller who holds the permission to read or to manage every program. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?int  $instructorCount  How many people are on its list of instructors whom the caller may be shown by name, as listProgramInstructors gives them, active or not; given only to a caller who holds the permission to read the instructors of every program (CERT-11). Left out for a program of type event, which holds none (EVT-1).
     * @param  ?SessionSummary  $lastSession  Its last session: a published session of it, not canceled and not private, that has started, the one that started last; left out where none has. A class and an event give it alike.
     * @param  ?SessionSummary  $nextSession  Its next session: a published session of it, not canceled and not private, that has not started, the one that starts first; left out where none is. A class and an event give it alike.
     * @param  ?ProgramYours  $yours  What it is to the caller's own person; left out for a caller with no person.
     * @param  ?ProgramDemand  $demand  The demand for it, in numbers; given only to a caller who holds the permission to read the demand for every program, or who teaches it. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?PayArrangement  $payArrangement  How the instructors of every session of it that states none of its own are paid; given only to a caller who holds the permission to read the pay of instructors or to set it; left out where it states none. Left out for a program of type event, which holds none (EVT-1).
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, and so offered to no new session; left
     *                                          out while it is offered.
     * @param  ?ProgramPicture  $picture  Its picture, which every session of it shows as its own: the URL of its read, with its id, width and height; left out where it has none.
     * @param  ?ProgramRecord  $record  The program the permission of a field shown with one is asked of; null where the caller is to be given none of them.
     * @param  list<LineTypeTaxClass>  $taxClasses  The lines of every session of it set apart in a tax class of their own (PAY-67), level by level, those in force alone, each naming its level, the seat (`classSeat`) before the materials fee (`materialsFee`); empty where none is. Given only to a caller who holds the permission to read the tax table or to manage it.
     * @param  ?int  $pricingLevelChangeSecondsBefore  Until how many seconds before a session starts a person changes the pricing level of their own registration, their child's, or one they registered and paid for, as the program states it (EVT-44); left out where it states none, for the setting sessionPricingLevelChangeSecondsBefore where pricingLevelChangeAllowed is true.
     * @param  ?bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration to a session of it at all; false allows no change, whatever the setting says (EVT-44).
     * @param  ?list<ProgramLink>  $links  The links it lists of its own, such as a video every session of it uses or a page to read before coming, in order; every session of it shows them after its documents and before its own links. Given to whoever manages programs, who sets them, and empty where it lists none; left out for every other caller (EVT-11).
     * @param  ?bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline gives back nothing of the materials fee, as the program states it (EVT-7); left out where it states none, for the setting sessionKeepsMaterialsFee.
     * @param  ?bool  $reviewsAsked  Whether its sessions ask the people checked in for a review once attendance is handed in (EVT-47), as the program states it; left out where it states none, for the setting reviewsAsked. Given to a caller signed in, and to no visitor.
     * @param  ?bool  $effectiveReviewsAsked  Whether its sessions ask the people checked in for a review once attendance is handed in, in force: its own, or the setting reviewsAsked's where it states none (EVT-47). Given to a caller signed in, as reviewsAsked is, and left out for a program of type event, which asks none.
     * @param  ?int  $cancelSecondsBefore  The seconds before it starts until which a cancel gives back everything, which a new session of it starts with as its own (EVT-1, EVT-7); left out where it states none, so a new session takes the setting sessionCancelSecondsBefore.
     * @param  ?int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid, which a new session of it starts with; left out where it states none, for the setting sessionCancellationFeePercent.
     * @param  ?int  $registrationClosesSecondsBefore  How many seconds before it starts registration closes, which a new session of it starts with; left out where it states none, for the setting sessionRegistrationClosesSecondsBefore.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<ProgramInclude>  $includable  Every include this caller may be given for this program, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<ProgramInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (API-25). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ProgramType $type,
        public bool $agreementsAsked,
        public SessionRegistration $registration,
        #[AtMost(ProgramFields::MOST_CATEGORIES)] public array $categories,
        public WhoCanCome $whoCanCome,
        public string $description,
        public string $descriptionText,
        #[AtMost(PricingLevels::MOST)] public array $pricingLevels,
        #[MayBeLeftOut] #[References('certification')] #[AtMost(ProgramCertifications::MOST_GRANTED)] public ?array $grantedCertifications,
        #[MayBeLeftOut] #[References('certification')] #[AtMost(ProgramCertifications::MOST_GRANTED)] public ?array $refreshedCertifications,
        #[MayBeLeftOut] #[References('certification')] #[AtMost(ProgramCertifications::MOST_REQUIRED)] public ?array $requiredCertifications,
        #[MayBeLeftOut] #[Derived] public ?bool $needsMoreInstructors,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[AtMost(AttachedDocuments::MOST)] public array $documents,
        #[AtMost(ListedItems::MOST)] public array $itemIds,
        #[AtMost(SessionReviewPictures::MOST_ON_PROGRAM)] public array $sessionReviewPictures,
        #[Derived] public EffectiveTerms $effectiveTerms,
        #[MayBeLeftOut] public ?int $lengthSeconds = null,
        #[MayBeLeftOut] public ?int $seats = null,
        #[ShownWith(Permission::EventsProgramView, Permission::EventsProgramEdit)] public ?SessionAccess $access = null,
        #[MayBeLeftOut] public ?string $rosterType = null,
        #[MayBeLeftOut] public ?bool $rosterTypeDeclared = null,
        #[MayBeLeftOut] public ?RosterScope $rosterScope = null,
        #[MayBeLeftOut] #[AtMost(ProgramEditableFields::MOST)] public ?array $instructorEditableFields = null,
        #[ShownWith(Permission::EventsProgramView, Permission::EventsProgramEdit)] #[MayBeLeftOut] #[References('certification')] public ?Reference $instructorCertification = null,
        #[ShownWith(Permission::EventsProgramInstructorView)] #[MayBeLeftOut] #[Derived] public ?int $instructorCount = null,
        #[MayBeLeftOut] #[Derived] public ?SessionSummary $lastSession = null,
        #[MayBeLeftOut] #[Derived] public ?SessionSummary $nextSession = null,
        #[MayBeLeftOut] #[Derived] public ?ProgramYours $yours = null,
        #[ShownWith(Permission::EventsDemandView, Permission::EventsDemandMineView)] #[MayBeLeftOut] #[Derived] public ?ProgramDemand $demand = null,
        #[ShownWith(Permission::MoneyPersonEarningView, Permission::MoneyPayArrangementEdit)] #[MayBeLeftOut] public ?PayArrangement $payArrangement = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $retiredAt = null,
        #[MayBeLeftOut] public ?ProgramPicture $picture = null,
        private ?ProgramRecord $record = null,
        #[ShownWith(Permission::MoneyTaxTableView, Permission::MoneyTaxClassEdit)] #[AtMost(PricingLevels::MOST, PricingLevels::MOST)] public array $taxClasses = [],
        #[MayBeLeftOut] public ?int $pricingLevelChangeSecondsBefore = null,
        #[MayBeLeftOut] public ?bool $pricingLevelChangeAllowed = null,
        #[ShownWith(Permission::EventsProgramEdit)] #[MayBeLeftOut] #[AtMost(AtMost::MOST_IN_RECORD)] public ?array $links = null,
        #[MayBeLeftOut] public ?bool $keepsMaterialsFee = null,
        #[MayBeLeftOut] public ?bool $reviewsAsked = null,
        #[MayBeLeftOut] #[Derived] public ?bool $effectiveReviewsAsked = null,
        #[MayBeLeftOut] public ?int $cancelSecondsBefore = null,
        #[MayBeLeftOut] public ?int $cancellationFeePercent = null,
        #[MayBeLeftOut] public ?int $registrationClosesSecondsBefore = null,
        /** @var array<string, object> */
        #[IncludeDependent(ProgramInclude::class)] public ?array $included = null,
        /** @var list<ProgramInclude> */
        #[IncludeDependent(ProgramInclude::class)] public ?array $includable = null,
        /** @var list<ProgramInclude> */
        #[IncludeDependent(ProgramInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The program with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a program among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<ProgramInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof ProgramInclude));
    }

    /**
     * The program, which the permission of the fields shown with one is asked of.
     */
    #[\Override]
    public function shownFor(): ?ProgramRecord
    {
        return $this->record;
    }
}
