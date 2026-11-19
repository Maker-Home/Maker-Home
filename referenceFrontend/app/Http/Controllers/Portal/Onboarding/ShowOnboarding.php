<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationList;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonList;
use App\ApiClient\PersonSort;
use App\ApiClient\Refusal;
use App\ApiClient\Standing;
use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding`: the first page of onboarding (docs/design.md MEM-22, POR-12), for the people
 * who onboard a new member, made for a phone. At the top, Type a name, a search sent to this page (`q`),
 * and Scan a code beside it, which reads the member's badge ({@see IdentifyByScan}). Under it, the people
 * found by the name, those still to onboard first and then those who hold every certification required to
 * enter, marked Onboarded. Under them, Waiting: the people in good standing who do not hold what entering
 * requires, the newest joined first, a page at a time, and More, a link that adds the next page under them.
 *
 * The tool is for a person who may record an ID check, which the menu's entry asks too. One who may not
 * finds the page's title and the kit's sentence, with the field and Scan a code drawn disabled, and the
 * page calls nothing. Whether a person holds what entering requires is a filter of the list of people
 * that asks the permission to view holdings: a caller without it is given one read of the names found,
 * with no row marked Onboarded, and the kit's sentence in place of Waiting. Where no certification is
 * required to enter, the filter is true of everyone, though nobody was onboarded: for a caller who may
 * read certifications, the page reads whether any is required (one row of the list), and where none is,
 * it marks nobody Onboarded and says why Waiting is empty in place of reading it.
 *
 * Each part a press redraws is a part of the page ({@see self::RESULTS}, {@see self::WAITING},
 * {@see self::SCAN}): the name's form redraws the results and the address follows, More redraws Waiting
 * with the next rows added, and a scan redraws the panel, whose answer line says why a code was refused.
 */
final readonly class ShowOnboarding
{
    /** The page's title. */
    public const string TITLE = 'Onboarding';

    /** The query field of the name typed. */
    public const string NAME = 'q';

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

    /** How many people a page of results or of Waiting holds. */
    public const int PAGE = 25;

    /** What Waiting says where nobody waits. */
    public const string NOBODY_WAITING = 'Nobody is waiting.';

    /** What Waiting says where no certification is required to enter, so nobody can be waiting. */
    public const string NONE_REQUIRED = 'No certification is required to enter yet, so this list is empty. An admin sets one under Certifications.';

    /** The most pages of Waiting shown after the first, so a page asks the API a bounded number of times. */
    public const int MOST_MORE = 40;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $caller  What the person may do.
     * @param  AdminFeedback  $feedback  The answer to the last scan.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The time zone a day is written in.
     * @param  UrlGenerator  $urls  The page's routes.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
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
     * @param  Request  $request  The request, with the name typed and the pages of Waiting shown.
     */
    public function __invoke(Request $request): Response
    {
        $permitted = $this->caller->holds(PermissionKey::MembersIdentityCheckRecord);
        $name = trim(FormInput::query($request, self::NAME) ?? '');
        $seesHoldings = $this->caller->holds(PermissionKey::CertificationsHoldingView);
        $noneRequired = $permitted && $this->noneRequired();
        $after = self::after($request);

        return new Response($this->views->make('portal.onboarding.index', [
            'title' => self::TITLE,
            'permitted' => $permitted,
            'noPermission' => $permitted ? null : NoPermission::WORDS,
            'name' => $name,
            'results' => $permitted && $name !== '' ? $this->results($name, $seesHoldings && ! $noneRequired) : null,
            'waiting' => $permitted ? ($seesHoldings ? ($noneRequired ? ['rows' => [], 'more' => null, 'refusal' => null, 'empty' => self::NONE_REQUIRED] : $this->waiting($name, $after)) : NoPermission::WORDS) : null,
            'scan' => [
                'action' => $this->urls->route('portal.onboarding.scan'),
                ...($this->scanned() ?? ['answer' => null, 'tone' => null]),
            ],
            'search' => $this->urls->route('portal.onboarding'),
        ])->render());
    }

    /**
     * The people found by the name: those who do not hold what entering requires, then those who do,
     * marked Onboarded; or, for a caller who may not view holdings or where entering requires nothing,
     * everyone found, none marked.
     *
     * @param  string  $name  The name typed.
     * @param  bool  $seesHoldings  Whether the rows are read by holdings.
     * @return array{rows: list<array<string, mixed>>, refusal: ?ShownRefusal}
     */
    private function results(string $name, bool $seesHoldings): array
    {
        if (! $seesHoldings) {
            $found = $this->api->listPeople(search: $name, limit: self::PAGE);

            return $found instanceof PersonList
                ? ['rows' => $this->rows($found->items, false), 'refusal' => null]
                : ['rows' => [], 'refusal' => $this->refusals->forPerson($found, 'listPeople')];
        }
        $rows = [];
        foreach ([false, true] as $holds) {
            $found = $this->api->listPeople(search: $name, holdsCertificationsToEnter: $holds, limit: self::PAGE);
            if ($found instanceof Refusal) {
                return ['rows' => $rows, 'refusal' => $this->refusals->forPerson($found, 'listPeople')];
            }
            $rows = [...$rows, ...$this->rows($found->items, $holds)];
        }

        return ['rows' => $rows, 'refusal' => null];
    }

    /**
     * Waiting: the first page, then each page already shown after it, and the address of More where
     * another page follows.
     *
     * @param  string  $name  The name typed, kept in More's address.
     * @param  list<string>  $after  The cursors of the pages already shown after the first.
     * @return array{rows: list<array<string, mixed>>, more: ?string, refusal: ?ShownRefusal, empty: string}
     */
    private function waiting(string $name, array $after): array
    {
        $rows = [];
        $read = [];
        $next = null;
        foreach ([null, ...$after] as $cursor) {
            $page = $this->api->listPeople(standing: Standing::Good, holdsCertificationsToEnter: false, sort: PersonSort::MinusCreatedAt, cursor: $cursor, limit: self::PAGE);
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
        $query = $name === '' ? [] : [self::NAME => $name];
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
        if (! $this->caller->holds(PermissionKey::CertificationsCertificationView)) {
            return false;
        }
        $required = $this->api->listCertifications(requiredToEnter: true, limit: 1);

        return $required instanceof CertificationList && $required->items === [];
    }

    /**
     * Each person as a row: the display name, the legal name where it differs, the day they joined, and
     * the address of their page.
     *
     * @param  list<Person>  $people  The people, as the list answers them.
     * @param  bool  $onboarded  Whether each holds what entering requires.
     * @return list<array{id: string, name: string, legalName: ?string, joined: ?string, open: string, onboarded: bool}>
     */
    private function rows(array $people, bool $onboarded): array
    {
        $zone = $this->organization->zone();

        return array_map(fn (Person $person): array => [
            'id' => $person->id,
            'name' => $person->displayName,
            'legalName' => is_string($person->legalName) && $person->legalName !== '' && $person->legalName !== $person->displayName ? $person->legalName : null,
            'joined' => $person->createdAt === null ? null : 'Joined '.OnboardingWords::day($person->createdAt, $zone),
            'open' => $this->urls->route('portal.onboarding.person', ['personId' => $person->id]),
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
        $cursors = array_values(array_filter(is_array($given) ? $given : [], static fn (mixed $cursor): bool => is_string($cursor) && $cursor !== ''));

        return array_slice($cursors, 0, self::MOST_MORE);
    }
}
