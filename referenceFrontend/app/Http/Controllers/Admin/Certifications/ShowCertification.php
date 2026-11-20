<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\AutomaticChannel;
use App\ApiClient\PeopleSetKey;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/certifications/{certificationId}`: one certification's page (docs/design.md CERT-1, CERT-4,
 * CERT-6, CERT-9, CERT-13): its Facts (readCertification), the Required by card, and its Holders, a page
 * of the API's list of holdings (listCertificationHoldings) by the person's name, read where the caller may
 * see holdings, each with where it stands today, its days, its last grant with its note, and Revoke where
 * the caller may revoke. The holdings' list gives a caller only the people whose names they may see.
 * Grant leads to a search of the roll, from which the person's own form grants it; it is drawn where the
 * caller may grant, for a certification that is granted by hand and not deleted. Edit and Delete are
 * drawn where the caller may manage certifications. Times are shown in the organization's time zone.
 * Where the course that grants it has a channel the caller may see (listAutomaticChannels), the Facts name
 * it, and say that people are removed from it when the certification expires or is revoked, where it does.
 * Edit's save, Delete's refusal and Revoke's save each redraw the page's parts in place ({@see EDITED},
 * {@see HEAD}, {@see HOLDERS}); Delete done goes on to the list.
 *
 * Required by is not drawn from the API: no operation lists the tools and areas that require one
 * certification, and a list of tools or areas carries no requirements, so the card says where to see them.
 */
final readonly class ShowCertification
{
    /** The query's name of the holders' cursor. */
    public const string HOLDERS_CURSOR = 'holdersCursor';

    /** The part that holds the page's title, Edit and Delete, and Delete's refusal. */
    public const string HEAD = 'certificationHead';

    /** The part that holds the holders, with Grant in its head, which a revoke and a grant made from Grant redraw. */
    public const string HOLDERS = 'certificationHoldersList';

    /**
     * The parts an edit redraws: the title, the facts, and the holders, whose Grant follows whether it is
     * granted by hand.
     */
    public const string EDITED = 'certificationHead certificationFactsCard certificationHoldersList';

    /** The most channels of the course that grants it that are named. */
    private const int MOST_COURSE_CHANNELS = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The holders' refusal as a person reads it.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the holders' cursor in its query.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response
    {
        $certification = $this->api->readCertification($certificationId);
        if ($certification instanceof Refusal) {
            return $this->pages->refusedPage($certification, 'readCertification', 'Certification');
        }
        $cursor = FormInput::query($request, self::HOLDERS_CURSOR);
        $holders = null;
        if ($this->access->holds(PermissionKey::CertificationsHoldingView)) {
            $listed = $this->api->listCertificationHoldings($certification->id, cursor: $cursor);
            $holders = $listed instanceof Refusal ? $this->refusals->forPerson($listed, 'listCertificationHoldings') : $listed;
        }

        $courseChannels = [];
        if ($certification->course !== null && $this->access->holds(PermissionKey::MessagesChannelView)) {
            $channels = $this->api->listAutomaticChannels(PeopleSetKey::CompletedCourse, $certification->course->id, limit: self::MOST_COURSE_CHANNELS);
            $courseChannels = $channels instanceof Refusal ? [] : array_map(static fn (AutomaticChannel $channel): string => $channel->name, $channels->items);
        }

        return new Response($this->views->make('admin.certifications.show', [
            'certification' => $certification,
            'courseChannels' => $courseChannels,
            'holders' => $holders,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::CertificationsCertificationManage),
            'mayGrant' => $this->access->holds(PermissionKey::CertificationsHoldingGrant),
            'mayRevoke' => $this->access->holds(PermissionKey::CertificationsHoldingRevoke),
            'zone' => $this->time->zone(),
        ])->render());
    }
}
