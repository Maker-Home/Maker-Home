<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\DirectorySyncWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Roles\PermissionMeanings;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}`: one certification's page (docs/design.md CERT-1, CERT-4,
 * CERT-6, CERT-9, CERT-13, CERT-15, ADM-1): its Facts (readCertification), its Requirements, the Required by card, and its Holders, the
 * list of its holdings ({@see CertificationHoldingList}), a page of listCertificationHoldings for it by the
 * person's name at a time by the kit's cursor, read where the caller may see holdings, under the list's
 * bar (Views, Status, Apply), each with where it stands today, its days,
 * its last grant with its note, and Revoke where the caller may revoke. An address the list's reader had
 * to mend is answered with a redirect to it before anything is read. The holdings' list gives a caller only the people whose names they may see.
 * Grant leads to a search of the roll, from which the person's own form grants it; it is drawn where the
 * caller may grant, for a certification that is granted by hand and not deleted. Edit and Delete are
 * drawn where the caller may manage certifications. Times are shown in the organization's time zone.
 * Where the course that grants it has a directory sync the caller may see (listDirectorySyncs), the Facts
 * name its channel as "{chat service}: {channel}", and say that people are removed from it when the
 * certification expires or is revoked, where it does.
 * Edit's save, Delete's refusal and Revoke's save each redraw the page's parts in place ({@see EDITED},
 * {@see HEAD}, {@see HOLDERS}); Delete done goes on to the list. What it gives (CERT-2, PRM-3) is a card of
 * its own ({@see GIVES}): what it opens, and what it carries, its extra permissions named by the catalogue
 * (listPermissions), read only where it carries some and the caller may read the catalogue. Edit
 * permissions there is drawn for a holder of the global admin permission alone, and its save redraws
 * that card with the head ({@see PERMISSIONS_SAVED}). Delete carries the certification's version tag as the
 * page read it (App\Support\Admin\RecordTags).
 *
 * Edit holds every field of the certification, its requirements and its documents among them (CNT-7). The
 * forms that stay apart, and why: Edit permissions is a system admin's alone, reviewed before it saves, and
 * every system admin is told; New document makes another record; Grant and Revoke change a person's
 * holding, another record; Delete is an act.
 *
 * Required by is not drawn from the API: no operation lists the tools and areas that require one
 * certification, and a list of tools or areas carries no requirements, so the card says where to see them.
 */
final readonly class ShowCertification
{
    /** The part that holds the page's title, Edit and Delete, and Delete's refusal. */
    public const string HEAD = 'certificationHead';

    /** The part that holds the holders, with Grant in its head, which a revoke and a grant made from Grant redraw. */
    public const string HOLDERS = 'certificationHoldersList';

    /**
     * The parts an edit redraws: the title, the facts, the requirements, the documents, and the holders, whose
     * Grant follows whether it is granted by hand.
     */
    public const string EDITED = 'certificationHead certificationFactsCard certificationRequirementsCard certificationDocuments certificationHoldersList';

    /** The part that holds what it gives. */
    public const string GIVES = 'certificationGivesCard';

    /** The parts a save of what it carries redraws: that card, and the head, whose Delete carries the certification's version tag, which the save changes. */
    public const string PERMISSIONS_SAVED = 'certificationHead certificationGivesCard';

    /** The most directory syncs of the course that grants it that are named. */
    private const int MOST_COURSE_SYNCS = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The holders' refusal as a person reads it.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  Factory  $views  Blade.
     * @param  CertificationHoldingList  $holdings  The list of its holders.
     * @param  ListRegistry  $lists  The registered lists, that one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  PermissionCatalogue  $catalogue  The meanings of the extra permissions it carries.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private Factory $views,
        private CertificationHoldingList $holdings,
        private ListRegistry $lists,
        private ListBars $bars,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the holders' filters, open view and cursor in its query.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response|RedirectResponse
    {
        $list = $this->lists->named(CertificationHoldingList::ROUTE);
        $query = null;
        $bar = null;
        if ($this->access->holds(PermissionKey::CertificationsCertificationHoldingView, PermissionKey::CertificationsCertificationHoldingMineView)) {
            $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), [CertificationHoldingList::PARAMETER => $certificationId]));
            $asked = FormInput::query($request, ListDeclaration::VIEW);
            $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
            $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
            if ($mended !== null) {
                return new RedirectResponse($mended, 303);
            }
            $bar = $this->bars->bar($list, $query, $view);
            if ($bar->openView !== $view) {
                return new RedirectResponse($this->bars->address($list, $query, null), 303);
            }
        }
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', 'Certification');
        }
        $holders = null;
        if ($query !== null) {
            $listed = $this->holdings->page($query);
            $holders = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listCertificationHoldings') : $listed;
        }

        $courseChannels = [];
        if ($certification->course !== null && $this->access->holds(PermissionKey::MessagesDirectorySyncView)) {
            $syncs = $this->api->listDirectorySyncs(PeopleSetKey::CompletedCourse, $certification->course->id, limit: self::MOST_COURSE_SYNCS);
            $courseChannels = $syncs instanceof Refusal ? [] : array_map(DirectorySyncWords::channel(...), $syncs->items);
        }

        return new Response($this->views->make('admin.certifications.show', [
            'certification' => $certification,
            'courseChannels' => $courseChannels,
            'holders' => $holders,
            'bar' => $bar,
            'cursor' => $query?->get(ListDeclaration::CURSOR),
            'kept' => $query === null ? [] : [CertificationHoldingList::PARAMETER => $certificationId, ...$query->withoutPage()],
            'mayManage' => $this->access->holds(PermissionKey::CertificationsCertificationManage),
            'mayGrant' => $this->access->holds(PermissionKey::CertificationsCertificationHoldingCreate),
            'mayRevoke' => $this->access->holds(PermissionKey::CertificationsCertificationHoldingRevoke),
            'mayEditPermissions' => $this->access->holds(PermissionKey::SystemGlobalAdmin),
            'meanings' => $certification->permissionsApart !== [] && $this->access->holds(PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView)
                ? PermissionMeanings::of($this->catalogue->all()) : [],
            'zone' => $this->time->zone(),
        ])->render());
    }
}
