<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiPool;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}`: one certification's page, which is its form (docs/design.md
 * CERT-1, CERT-2, CERT-4, CERT-6, CERT-7, CERT-9, CERT-13, CERT-15, PRM-3, PRM-7, ADM-1, D317,
 * readCertification), under its head. Opened from the list of certifications, its head steps through that
 * list ({@see Stepping}, with readCertificationNeighbors asked once the certification is given) and Back leads
 * to the list as it was filtered; opened any other way, Back alone leads to the list.
 *
 * Its fields stand open and filled in, in sections the head's Save sends ({@see ChangeCertification}):
 * Details, its own fields; Requirements, what a person must have before it is granted; Documents, those it
 * carries (CNT-7); and Permissions, what it gives: what it opens and what it carries, its permissions and
 * where they reach (PRM-3), with who may grant it. A Save where what it carries changed leads to the review
 * before anything is saved. Who may change which group, and what each group offers, is
 * {@see CertificationScreen}'s: a list refused closes its group alone. A deleted certification takes no
 * change: its fields are drawn disabled and its head draws no Save. After the form stand its Holders, the list
 * of its holdings ({@see CertificationHoldingList}) under the list's bar, read where the caller may see
 * holdings, with Grant in its head and Revoke on each row, each acting in place on that list alone and
 * leaving the form as typed (neither moves the certification's version tag). Its one act, Delete, stands in
 * More. Where the course that grants it has a directory sync the caller may see, Details names its
 * channel. Times are shown in the organization's time zone.
 */
final readonly class ShowCertification
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'certificationForm';

    /** The part that holds the head. */
    public const string HEAD = 'certificationHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'certificationFields';

    /** The parts Save and Discard redraw: the head, whose title is the certification's name, and the form, drawn again with its new version tag. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** The part that holds the holders, with Grant in its head, which a revoke and a grant made from Grant redraw. */
    public const string HOLDERS = 'certificationHoldersList';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Certifications';

    /** The most directory syncs of the course that grants it that are named. */
    private const int MOST_COURSE_SYNCS = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together, for the certification's neighbors.
     * @param  CertificationScreen  $screen  What the form opens and offers.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  AdminFeedback  $feedback  What a save of two calls left, where the second was refused.
     * @param  RefusalsForPeople  $refusals  The holders' refusal as a person reads it.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  CertificationHoldingList  $holdings  The list of its holders.
     * @param  ListRegistry  $lists  The registered lists.
     * @param  ListBars  $bars  The holders' bar.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The key the save of what it carries sends.
     */
    public function __construct(
        private ApiPool $pool,
        private CertificationScreen $screen,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private CertificationHoldingList $holdings,
        private ListRegistry $lists,
        private ListBars $bars,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list it was opened from, the holders' filters, open view and cursor in its query, and what the last sending of the form left.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response|RedirectResponse
    {
        $fromList = array_filter(array_intersect_key($request->query->all(), [ListAddress::FIELD => true, Stepping::AT => true]), 'is_string');
        $asked = array_diff_key($request->query->all(), [ListAddress::FIELD => true, Stepping::AT => true]);
        $list = $this->lists->named(CertificationHoldingList::ROUTE, CertificationHoldingList::OPERATION);
        $query = null;
        $bar = null;
        // Who is calling, alone; then the certification, its holders and what their bar reads, together with the organization.
        $this->access->token();
        $askedCertification = $this->pool->readCertification($certificationId);
        if ($this->access->mayCall('listCertificationHoldings')) {
            $query = $this->bars->shownOnly($list, ListReader::read($list, $asked, [CertificationHoldingList::PARAMETER => $certificationId]));
            $view = FormInput::query($request, ListDeclaration::VIEW);
            $view = $view !== null && $this->bars->namesView($list, $view) ? $view : null;
            $mended = $this->bars->mended($list, $asked, $query, $view);
            if ($mended !== null) {
                return new RedirectResponse(self::withList($mended, $fromList), 303);
            }
            $this->bars->ask($list, $query);
            $bar = $this->bars->bar($list, $query, $view, $fromList);
            if ($bar->openView !== $view) {
                return new RedirectResponse(self::withList($this->bars->address($list, $query, null), $fromList), 303);
            }
        }
        $certification = $askedCertification->answer();
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', 'Certification');
        }
        // Once the certification is given, together: its holders, the neighbors, its course's channels and what its fields offer.
        $askedHolders = $query === null ? null : $this->holdings->ask($query);
        $steps = $this->stepping->ask($request, CertificationList::ROUTE, CertificationList::OPERATION, $certificationId, 'admin.certifications.show', 'certificationId');
        $askedSyncs = $certification->course !== null && $this->access->mayCall('listDirectorySyncs')
            ? $this->pool->listDirectorySyncs(PeopleSetKey::CompletedCourse, $certification->course->id, limit: self::MOST_COURSE_SYNCS) : null;
        $drawn = $this->screen->drawn($certification, $request);
        $this->pool->send();
        $listed = $askedHolders?->answer();
        $holders = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listCertificationHoldings') : $listed;
        $syncs = $askedSyncs?->answer();
        $courseChannels = $syncs === null || $syncs instanceof Refusal ? [] : array_map(DirectorySyncWords::channel(...), $syncs->items);
        $deleted = $certification->retiredAt !== null;

        return new Response($this->views->make('admin.certifications.show', [
            'certification' => $certification,
            'steps' => $this->stepping->drawn($steps) ?? Steps::backAlone($this->urls->route(CertificationList::ROUTE), self::BACK_TO),
            'fromList' => $fromList,
            'etag' => RecordTags::forForm($request, CreateCertification::FORM, $certification->etag),
            ...$drawn,
            'saveWhyOff' => $deleted || $drawn['open']['fields'] || $drawn['open']['grid'] ? null : NoPermission::WORDS,
            'fieldsDrawn' => CertificationInput::drawnDigest($certification, $drawn['open']['areas'], $drawn['open']['courses'], $drawn['open']['fields'] && $drawn['agreementsRefused'] === null),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            // The key the save of what it carries sends, kept where an answer's outcome was not known (API-4).
            'idempotencyKey' => $this->keys->forForm($request, CreateCertification::FORM),
            'courseChannels' => $courseChannels,
            'holders' => $holders,
            'bar' => $bar,
            'cursor' => $query?->get(ListDeclaration::CURSOR),
            'holdersKept' => $query === null ? [] : [CertificationHoldingList::PARAMETER => $certificationId, ...$query->withoutPage()],
            'zone' => $this->time->zone(),
        ])->render());
    }

    /**
     * An address of the page with the list it was opened from kept in its query.
     *
     * @param  string  $address  The address.
     * @param  array<string, string>  $fromList  The list's address and place, as the page's query carried them.
     */
    private static function withList(string $address, array $fromList): string
    {
        return $fromList === [] ? $address : $address.(str_contains($address, '?') ? '&' : '?').http_build_query($fromList);
    }
}
