<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Home;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Setting;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminDashboard;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin`: the home of the person's roles (docs/design.md QUE-1): the queues given to a role they
 * hold, each with how many items are in it now (listQueues), paged by the API's cursor. The queues are
 * always asked for: whether a person works a queue is a relationship the API answers from the queue's
 * roles (D155), not a permission a role lists, so the home cannot know beforehand. A person the API
 * answers with no queue, or refuses as holding no permission for it, is told that no queue is given to
 * a role they hold; any other refusal is shown in the API's words, on a page answered with the status
 * that refusal has on every screen ({@see AdminAnswers::statusOf()}). A queue key this frontend's client
 * does not know, which a newer server may list, is shown with its count and without a link, since its
 * page cannot be opened here until the frontend is brought up to date.
 *
 * Until the organization's name, time zone and currency are set (OPS-9, W-113 step 5), a person who
 * may see the settings is shown a card that names each one not yet set and leads to it (readSetting).
 * Times show and daily jobs run in the starting zone until then.
 *
 * Under the queues, the cards of what needs attention and what is worth a glance, each drawn only for a
 * person the API says may read it, so a small role's home is short: finding a person and the
 * people by the standing of their membership, links into the list of people that ask nothing; and the server and its backups, the
 * plugins with recent faults, the failed jobs, who is over a limit, the keys gone quiet and the last
 * import ({@see AdminDashboard}). No card shows a total that no operation gives.
 */
final readonly class ShowHome
{
    /** The settings that hold the organization's details, as the server declares them. */
    public const array ORGANIZATION_SETTINGS = ['organizationName' => 'Its name', 'organizationTimeZone' => 'Its time zone', 'organizationCurrency' => 'Its currency'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may see.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  AdminDashboard  $dashboard  The cards of what needs attention.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private AdminDashboard $dashboard,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $queues = $this->api->listQueues($cursor);
        $refusal = null;
        $status = 200;
        if ($queues instanceof Refusal) {
            $shown = $this->refusals->forPerson($queues, 'listQueues');
            if ($queues->error->code !== RefusalCode::PermissionMissing->value) {
                $refusal = $shown;
                $status = AdminAnswers::statusOf($shown);
            }
            $queues = null;
        }

        $lastImport = $this->dashboard->lastImport();

        return new Response($this->views->make('admin.home.index', [
            'queues' => $queues,
            'refusal' => $refusal,
            'cursor' => $cursor,
            'canFindPeople' => $this->access->holds(PermissionKey::MembersPersonList),
            'unset' => $this->organizationUnset(),
            'server' => $this->dashboard->server(),
            'plugins' => $this->dashboard->plugins(),
            'failedJobs' => $this->dashboard->failedJobs(),
            'overLimits' => $this->dashboard->overLimits(),
            'quietKeys' => $this->dashboard->quietKeys(),
            'lastImport' => $lastImport,
            'importWaiting' => $this->dashboard->importWaiting($lastImport),
            'canListMemberships' => $this->access->holds(PermissionKey::MembersPersonList) && $this->access->holds(PermissionKey::MembersMembershipView),
        ])->render(), $status);
    }

    /**
     * The organization's details not yet set, for a person who may see the settings.
     *
     * @return array<string, string> Each setting's key with what it holds; empty where all are set, or
     *                               the person may not see the settings, or the API does not say.
     */
    private function organizationUnset(): array
    {
        if (! $this->access->holds(PermissionKey::SystemSettingView)) {
            return [];
        }
        $unset = [];
        foreach (self::ORGANIZATION_SETTINGS as $key => $holds) {
            $setting = $this->api->readSetting($key);
            if ($setting instanceof Setting && ! $setting->isSet) {
                $unset[$key] = $holds;
            } elseif ($setting instanceof Refusal) {
                $this->refusals->forPerson($setting, 'readSetting');
            }
        }

        return $unset;
    }
}
