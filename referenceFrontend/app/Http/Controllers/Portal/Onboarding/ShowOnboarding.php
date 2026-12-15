<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CertificationList;
use App\ApiClient\MembershipStatus;
use App\ApiClient\Person;
use App\ApiClient\PersonList;
use App\ApiClient\PersonSort;
use App\ApiClient\Program;
use App\ApiClient\ProgramList;
use App\ApiClient\Refusal;
use App\ApiClient\RosterScope;
use App\Enums\PageReason;
use App\Enums\ScanTone;
use App\Providers\PortalOnboardingServiceProvider;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\Combobox;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingPermissions;
use App\Support\Portal\OnboardingWords;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding`, and the same by POST: the first page of onboarding (docs/design.md MEM-22,
 * POR-12), for the people who onboard a new member, made for a phone. At the top, Type a name, the kit's
 * combobox (<x-combobox>), whose source is this page, with the words in `search`, and Scan a code beside
 * it, which reads the member's badge ({@see IdentifyByScan}). Under it, the people found by the name, from
 * the fewest letters the API takes, those still to onboard first and then those who hold every
 * certification required to enter, marked Onboarded, ten of each at most. The box's script asks this page
 * by POST as a person types and reads those rows alone, so a POST reads no Waiting. Under them, Waiting: the people who do not hold what entering
 * requires, first the new members whose first term waits for a program (MEM-24), then those in good standing, the
 * newest joined first, a page at a time, and More, a link that adds the next page under them.
 *
 * The tool is for a person who holds any of the permissions its steps act with ({@see OnboardingPermissions}),
 * however limited, which Orientation in the Utilities card of the home asks too (POR-22). One who holds none finds the page's title and the kit's
 * sentence, with the field and Scan a code drawn disabled, and the page calls nothing.
 *
 * For a caller who does not list every person, an instructor, the page is drawn by program: it reads the
 * programs they are on the list of instructors of (`listPrograms` with their id) and keeps those whose roster
 * type is Onboarding and whose roster scope shows members who have not completed them. For each, Waiting is
 * the list of their students who have not completed that program, newest first, and the name typed is
 * searched among those same students; with more than one such program, each has a Waiting of its own,
 * titled "{program} · Waiting", and each person found names the program they were found through. Each row opens the person's page with the program in its address
 * ({@see OnboardingFrom}). Where no program they teach is so set, the page says so in place of Waiting.
 *
 * For a caller who lists every person, whether a person holds what entering requires is a filter of the list of people
 * that asks the permission to view holdings: a caller without it is given one read of the names found,
 * with no row marked Onboarded, and the kit's sentence in place of Waiting. Where no certification is
 * required to enter, the filter is true of everyone, though nobody was onboarded: for a caller who may
 * read certifications, the page reads whether any is required (one row of the list), and where none is,
 * it marks nobody Onboarded and says why Waiting is empty in place of reading it.
 *
 * Each part a press redraws is a part of the page ({@see self::RESULTS}, {@see self::WAITING},
 * {@see self::SCAN}): Search, with the list of rows closed, redraws the results and the address follows,
 * More redraws Waiting with the next rows added, and a scan redraws the panel, whose answer line says why
 * a code was refused.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class ShowOnboarding
{
    /** The page's title. */
    public const string TITLE = 'Onboarding';

    /** The query field of the cursors of the pages of Waiting already shown after the first, in order. */
    public const string AFTER = 'after';

    /** The part that holds the people found by the name, which the name's form redraws. */
    public const string RESULTS = 'onboardingResults';

    /** The part that holds Waiting, which More redraws. */
    public const string WAITING = 'onboardingWaiting';

    /** The part that holds the scan panel, which a scan redraws. */
    public const string SCAN = 'onboardingScan';

    /** The name a scan's answer is kept under for the next page, and its refusal is named by. */
    public const string SCANNED = 'onboardingScan';

    /** How many people a page of Waiting holds. */
    public const int PAGE = 25;

    /** What Waiting says where nobody waits. */
    public const string NOBODY_WAITING = 'Nobody is waiting.';

    /** What Waiting says where no certification is required to enter, so nobody can be waiting. */
    public const string NONE_REQUIRED = 'No certification is required to enter yet, so this list is empty. An admin sets one under Certifications.';

    /** What the page says to an instructor where no program they teach onboards members who have not completed it. */
    public const string NO_PROGRAM = 'None of the programs you teach lists members who have not completed it.';

    /** The most programs read of an instructor: the largest page the API gives. */
    public const int MOST_PROGRAMS = 200;

    /** The most pages of Waiting shown after the first, so a page asks the API a bounded number of times. */
    public const int MOST_MORE = 40;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $caller  What the person may do.
     * @param  AdminFeedback  $feedback  The answer to the last scan.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The time zone a day is written in.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private CurrentPerson $caller,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the name typed and the pages of Waiting shown, or the name in its body for a POST.
     */
    public function __invoke(Request $request): Response
    {
        $permitted = OnboardingPermissions::canCallAny($this->caller);
        $words = TypedWords::sent($request);
        $name = $words->askable() ? $words->text : '';
        $rowsAlone = $request->isMethod('POST');
        $byProgram = $permitted && ! $this->caller->mayCall('listPeople');
        $sections = null;
        $results = null;
        $waiting = null;
        if ($byProgram) {
            $sections = $this->sections($request, $name, $rowsAlone);
            $results = $name === '' ? null : self::joined($sections['programs']);
        } elseif ($permitted) {
            $seesHoldings = $this->caller->mayCall('listCertificationHoldings');
            $noneRequired = $this->noneRequired();
            $results = $name !== '' ? $this->results($name, $seesHoldings && ! $noneRequired) : null;
            $waiting = $rowsAlone ? null : ($seesHoldings ? ($noneRequired ? ['rows' => [], 'more' => null, 'refusal' => null, 'empty' => self::NONE_REQUIRED] : $this->waiting($name, self::after($request))) : NoPermission::WORDS);
        }

        return new Response($this->views->make('portal.onboarding.index', [
            'title' => self::TITLE,
            'permitted' => $permitted,
            'noPermission' => $permitted ? null : NoPermission::WORDS,
            'words' => $words->text,
            'results' => $results,
            'waiting' => $waiting,
            'sections' => $sections,
            'scan' => [
                'action' => $this->urls->route('portal.onboarding.scan'),
                ...($this->scanned() ?? ['answer' => null, 'tone' => null]),
            ],
        ])->render());
    }

    /**
     * The page by program, for an instructor: one section for each program they teach whose roster type is
     * Onboarding and whose scope shows members who have not completed it, each with its results for the
     * name typed and its Waiting; a refusal of the programs, or a sentence where none is so set, in their place.
     *
     * @param  Request  $request  The request, with the pages of each Waiting shown.
     * @param  string  $name  The name typed.
     * @param  bool  $rowsAlone  Whether only the results are read, as the box's script asks, and no Waiting.
     * @return array{programs: list<array{id: string, title: ?string, results: ?array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal, more: bool}, waiting: ?array{rows: list<array<string, mixed>>, more: ?string, refusal: ?ShownRefusal, empty: string}}>, refusal: ?ShownRefusal, empty: ?string}
     */
    private function sections(Request $request, string $name, bool $rowsAlone): array
    {
        $programs = self::programsTaught($this->api, $this->caller->id());
        if ($programs instanceof Refusal) {
            return ['programs' => [], 'refusal' => $this->refusals->forPerson($programs, 'listPrograms'), 'empty' => null];
        }
        $given = $request->query->all()[self::AFTER] ?? [];
        $sections = [];
        foreach ($programs as $program) {
            $after = is_array($given) && is_array($given[$program->id] ?? null) ? self::cursors($given[$program->id]) : [];
            $sections[] = [
                'id' => $program->id,
                'title' => count($programs) > 1 ? $program->name : null,
                'results' => $name === '' ? null : $this->programResults($program->id, count($programs) > 1 ? $program->name : null, $name),
                'waiting' => $rowsAlone ? null : $this->programWaiting($program->id, $name, $after, is_array($given) ? $given : []),
            ];
        }

        return ['programs' => $sections, 'refusal' => null, 'empty' => $sections === [] ? self::NO_PROGRAM : null];
    }

    /**
     * The programs the tool is drawn by for an instructor: those they are on the list of instructors of
     * (`listPrograms` with their id), in its order, whose roster type is Onboarding and whose roster scope
     * shows members who have not completed them. Read once for the first page, and once for a scan.
     *
     * @param  ApiClient  $api  The API.
     * @param  ?string  $instructorId  The caller's id.
     * @return list<Program>|Refusal The refusal of the list.
     */
    public static function programsTaught(ApiClient $api, ?string $instructorId): array|Refusal
    {
        $listed = $api->listPrograms(instructorId: $instructorId, limit: self::MOST_PROGRAMS);
        if (! $listed instanceof ProgramList) {
            return $listed;
        }

        return array_values(array_filter($listed->items, static fn (Program $program): bool => $program->rosterType === PortalOnboardingServiceProvider::ROSTER_TYPE
            && ($program->rosterScope instanceof RosterScope ? $program->rosterScope : RosterScope::tryFrom($program->rosterScope ?? '')) === RosterScope::NotCompleted));
    }

    /**
     * The people found in every program's section, in one list of rows: each program's rows in turn, the first
     * refusal, and whether any program has more than it drew.
     *
     * @param  list<array{results: ?array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal, more: bool}}>  $programs  The sections.
     * @return array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal, more: bool}
     */
    private static function joined(array $programs): array
    {
        $joined = ['rows' => [], 'refusal' => null, 'more' => false];
        foreach ($programs as $program) {
            $results = $program['results'] ?? null;
            if ($results !== null) {
                $joined = ['rows' => [...$joined['rows'], ...$results['rows']], 'refusal' => $joined['refusal'] ?? $results['refusal'], 'more' => $joined['more'] || $results['more']];
            }
        }

        return $joined;
    }

    /**
     * The instructor's students who have not completed a program, found by the name, as the list answers an instructor.
     *
     * @param  string  $programId  The program.
     * @param  ?string  $programName  The program's name, which each row names where the instructor teaches several; null for none.
     * @param  string  $name  The name typed.
     * @return array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal, more: bool}
     */
    private function programResults(string $programId, ?string $programName, string $name): array
    {
        $found = $this->pool->listPeople(search: $name, notCompletedProgramId: $programId, limit: Combobox::ROWS)->answer();

        return $found instanceof PersonList
            ? ['rows' => $this->rows($found->items, false, $programId, $programName), 'refusal' => null, 'more' => $found->nextCursor !== null]
            : ['rows' => [], 'refusal' => $this->refusals->forPerson($found, 'listPeople'), 'more' => false];
    }

    /**
     * A program's Waiting: the instructor's students who have not completed it, newest first, the first page and
     * each page already shown after it, and the address of More where another page follows.
     *
     * @param  string  $programId  The program.
     * @param  string  $name  The name typed, kept in More's address.
     * @param  list<string>  $after  The cursors of this program's pages already shown after the first.
     * @param  array<array-key, mixed>  $given  Every program's cursors as the address gives them, kept in More's address.
     * @return array{rows: list<array<string, mixed>>, more: ?string, refusal: ?ShownRefusal, empty: string}
     */
    private function programWaiting(string $programId, string $name, array $after, array $given): array
    {
        $rows = [];
        $read = [];
        $next = null;
        foreach ([null, ...$after] as $cursor) {
            $page = $this->pool->listPeople(sort: PersonSort::MinusCreatedAt, notCompletedProgramId: $programId, cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return ['rows' => $rows, 'more' => null, 'refusal' => $this->refusals->forPerson($page, 'listPeople'), 'empty' => self::NOBODY_WAITING];
            }
            $rows = [...$rows, ...$this->rows($page->items, false, $programId)];
            if ($cursor !== null) {
                $read[] = $cursor;
            }
            $next = $page->nextCursor;
            if ($next === null) {
                break;
            }
        }
        $query = $name === '' ? [] : [TypedWords::FIELD => $name];
        $others = array_filter($given, static fn (mixed $cursors, int|string $id): bool => $id !== $programId && is_array($cursors), ARRAY_FILTER_USE_BOTH);
        $more = $next !== null && count($read) < self::MOST_MORE
            ? $this->urls->route('portal.onboarding', [...$query, self::AFTER => [...$others, $programId => [...$read, $next]]])
            : null;

        return ['rows' => $rows, 'more' => $more, 'refusal' => null, 'empty' => self::NOBODY_WAITING];
    }

    /**
     * The people found by the name: those who do not hold what entering requires, then those who do,
     * marked Onboarded; or, for a caller who may not view holdings or where entering requires nothing,
     * everyone found, none marked; and whether either list has more than it drew.
     *
     * @param  string  $name  The name typed.
     * @param  bool  $seesHoldings  Whether the rows are read by holdings.
     * @return array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal, more: bool}
     */
    private function results(string $name, bool $seesHoldings): array
    {
        if (! $seesHoldings) {
            $found = $this->pool->listPeople(search: $name, limit: Combobox::ROWS)->answer();

            return $found instanceof PersonList
                ? ['rows' => $this->rows($found->items, false), 'refusal' => null, 'more' => $found->nextCursor !== null]
                : ['rows' => [], 'refusal' => $this->refusals->forPerson($found, 'listPeople'), 'more' => false];
        }
        $rows = [];
        $more = false;
        foreach ([false, true] as $holds) {
            $found = $this->pool->listPeople(search: $name, holdsCertificationsToEnter: $holds, limit: Combobox::ROWS)->answer();
            if ($found instanceof Refusal) {
                return ['rows' => $rows, 'refusal' => $this->refusals->forPerson($found, 'listPeople'), 'more' => false];
            }
            $rows = [...$rows, ...$this->rows($found->items, $holds)];
            $more = $more || $found->nextCursor !== null;
        }

        return ['rows' => $rows, 'refusal' => null, 'more' => $more];
    }

    /**
     * Waiting: the new members whose first term waits for a program first, who stand pending until they complete
     * it (MEM-24), every one of them, newest first; then the members in good standing, the first page, then each
     * page already shown after it, and the address of More where another page follows.
     *
     * @param  string  $name  The name typed, kept in More's address.
     * @param  list<string>  $after  The cursors of the pages already shown after the first.
     * @return array{rows: list<array<string, mixed>>, more: ?string, refusal: ?ShownRefusal, empty: string}
     */
    private function waiting(string $name, array $after): array
    {
        $rows = [];
        $cursor = null;
        for ($pages = 0; $pages <= self::MOST_MORE; $pages++) {
            $waits = $this->pool->listPeople(firstTermWaits: true, holdsCertificationsToEnter: false, sort: PersonSort::MinusCreatedAt, cursor: $cursor, limit: self::PAGE)->answer();
            if ($waits instanceof Refusal) {
                return ['rows' => $rows, 'more' => null, 'refusal' => $this->refusals->forPerson($waits, 'listPeople'), 'empty' => self::NOBODY_WAITING];
            }
            $rows = [...$rows, ...$this->rows($waits->items, false)];
            $cursor = $waits->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        $read = [];
        $next = null;
        foreach ([null, ...$after] as $cursor) {
            $page = $this->pool->listPeople(status: MembershipStatus::Good, holdsCertificationsToEnter: false, sort: PersonSort::MinusCreatedAt, cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return ['rows' => $rows, 'more' => null, 'refusal' => $this->refusals->forPerson($page, 'listPeople'), 'empty' => self::NOBODY_WAITING];
            }
            $rows = [...$rows, ...$this->rows($page->items, false)];
            if ($cursor !== null) {
                $read[] = $cursor;
            }
            $next = $page->nextCursor;
            if ($next === null) {
                break;
            }
        }
        $query = $name === '' ? [] : [TypedWords::FIELD => $name];
        $more = $next !== null && count($read) < self::MOST_MORE
            ? $this->urls->route('portal.onboarding', [...$query, self::AFTER => [...$read, $next]])
            : null;

        return ['rows' => $rows, 'more' => $more, 'refusal' => null, 'empty' => self::NOBODY_WAITING];
    }

    /**
     * Whether entering is known to require no certification: read, one row of the list, only for a caller
     * who may read certifications. A refusal, or a caller who may not read them, counts as not known, and
     * the page reads by holdings as before.
     */
    private function noneRequired(): bool
    {
        if (! $this->caller->mayCall('listCertifications')) {
            return false;
        }
        $required = $this->pool->listCertifications(requiredToEnter: true, limit: 1)->answer();

        return $required instanceof CertificationList && $required->items === [];
    }

    /**
     * Each person as a row: the display name, the legal name where it differs, the day they joined, the
     * program they were found through where it is named, and the address of their page.
     *
     * @param  list<Person>  $people  The people, as the list answers them.
     * @param  bool  $onboarded  Whether each holds what entering requires.
     * @param  ?string  $programId  The program each was found through, which their page's address carries; null for none.
     * @param  ?string  $programName  The program's name, where the row names it; null for none.
     * @return list<array{id: string, name: string, legalName: ?string, joined: ?string, program: ?string, open: string, onboarded: bool}>
     */
    private function rows(array $people, bool $onboarded, ?string $programId = null, ?string $programName = null): array
    {
        $zone = $this->organization->zone();

        return array_map(fn (Person $person): array => [
            'id' => $person->id,
            'name' => $person->displayName,
            'legalName' => is_string($person->legalName) && $person->legalName !== '' && $person->legalName !== $person->displayName ? $person->legalName : null,
            'joined' => $person->createdAt === null ? null : 'Joined '.OnboardingWords::day($person->createdAt, $zone),
            'program' => $programName,
            'open' => $this->urls->route('portal.onboarding.person', ['personId' => $person->id, ...($programId === null ? [] : [OnboardingFrom::PROGRAM => $programId])]),
            'onboarded' => $onboarded,
        ], $people);
    }

    /**
     * The scan panel's answer kept for this page: its line and its tone; null where no scan was answered.
     *
     * @return ?array{answer: string, tone: ScanTone}
     */
    private function scanned(): ?array
    {
        $kept = $this->feedback->kept(self::SCANNED);
        $answer = $kept['answer'] ?? null;
        $tone = ScanTone::tryFrom($kept['tone'] ?? '');

        return $answer === null || $answer === '' || $tone === null ? null : ['answer' => $answer, 'tone' => $tone];
    }

    /**
     * The cursors of the pages of Waiting already shown after the first, as the query gives them: text
     * alone, at most {@see self::MOST_MORE}.
     *
     * @param  Request  $request  The request.
     * @return list<string>
     */
    private static function after(Request $request): array
    {
        $given = $request->query->all()[self::AFTER] ?? [];

        return self::cursors(is_array($given) ? $given : []);
    }

    /**
     * Cursors as the address gives them: text alone, at most {@see self::MOST_MORE}.
     *
     * @param  array<array-key, mixed>  $given  What the address gives.
     * @return list<string>
     */
    private static function cursors(array $given): array
    {
        $cursors = array_values(array_filter($given, static fn (mixed $cursor): bool => is_string($cursor) && $cursor !== ''));

        return array_slice($cursors, 0, self::MOST_MORE);
    }
}
