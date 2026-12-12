<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\HardwareRelease;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareWords;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware`: the Hardware page (docs/design.md D38, R586, R576, INT-14, ADM-1): everything the
 * organization has attached or placed, by name, under the list's bar, which holds Deleted alone, shown from
 * the start, and its built-in view, so the retired pieces are left out unless it asks for them alone, each with its type, its location, its status and when
 * it was last seen, its version and its screen. The pieces are read from `listHardware` a page at a
 * time, up to {@see HardwareReads::MOST_PAGES} pages; the page says so where more were left unread. Each
 * piece's status is the one read as the page was loaded, and the browser's reload shows it as it now is. Each piece's name leads to its page ({@see ShowHardware}), which is
 * its form and holds its acts, carrying the list's address, so that page steps through this list
 * ({@see HardwareList}); a row holds no act. A piece is added here, in a modal whose save redraws the list
 * ({@see LIST}).
 *
 * The releases hardware takes (HW-15) are read with the pieces, from `listHardwareReleases`, for the card
 * Releases under the list ({@see RELEASES}) and for Update all at the head of the page ({@see HEAD}), which
 * offers only a release some piece states it runs. Each press in the card redraws the card, the list and
 * the head, and an order of an update redraws the list and the head, so Update all follows what the
 * pieces state. A refusal of the read of the releases is drawn in the
 * card, and leaves the pieces drawn.
 *
 * While plain HTTP for legacy hardware is on (SEC-68), a red banner of words at the top of the page, above
 * the list and outside every part a press redraws, says so to a person who may read settings, and the head
 * offers Plain HTTP setting, which leads to the setting's page and is drawn disabled for one who may not
 * change settings; the setting is read only for a person who may read it. Each legacy piece carries a red status, Plain HTTP, for everyone who sees it, from its type's
 * entry in the client's catalogue, and where the setting was read and is off, the words that its calls are
 * refused.
 */
final readonly class ListHardware
{
    /** The part of the page that holds the pieces, which every press on the page redraws. */
    public const string LIST = 'hardwareList';

    /** The head of the page, which holds Update all and which a press on a release and an order of an update redraw. */
    public const string HEAD = 'hardwareHead';

    /** The card of the releases, which each press in it redraws with the list. */
    public const string RELEASES = 'hardwareReleases';

    /** The parts a press on a release redraws: the card, the list whose orders a deleted release ends, and the head. */
    public const string RELEASE_PARTS = self::RELEASES.' '.self::LIST.' '.self::HEAD;

    /** The parts an order of an update redraws: the list and the head. */
    public const string ORDER_PARTS = self::LIST.' '.self::HEAD;

    /** What Upload, Delete, Install update and Install all updates say, drawn disabled, to a person who may not manage hardware. */
    public const string MANAGE_NOT_GRANTED = 'You need permission to manage this hardware';

    /** What Update all says, drawn disabled, where no piece states it runs any release on file. */
    public const string UPDATE_ONE_FIRST = 'Update one reader first';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  HardwareReads  $reads  The pieces and the releases.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A refused read of the releases, as the card says it.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address that a row's link carries.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the person may read settings.
     */
    public function __construct(
        private ApiPool $pool,
        private HardwareReads $reads,
        private AdminResponses $responses,
        private RefusalsForPeople $refusals,
        private ListRegistry $lists,
        private ListBars $bars,
        private ClockInterface $clock,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the bar's filter in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(HardwareList::ROUTE, HardwareList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $retired = $query->bool(ListFilter::RETIRED) === true;
        // The pieces, the releases and the setting of plain HTTP, together with the organization.
        $askedHardware = $this->reads->askHardware($retired);
        $askedReleases = $this->reads->askReleases();
        $askedPlainHttp = $this->access->mayCall('readSetting') ? $this->pool->readSetting(HardwareWords::PLAIN_HTTP_SETTING) : null;
        $read = $this->reads->hardware($askedHardware, $retired);
        if ($read instanceof Refusal) {
            return $this->responses->refusedPage($read, 'listHardware', 'Hardware');
        }
        $hardware = $read['items'];
        $releases = $this->reads->releases(null, $askedReleases);

        return new Response($this->views->make('admin.hardware.index', [
            'hardware' => $hardware,
            'more' => $read['more'],
            'releases' => $releases instanceof Refusal ? $this->refusals->forPerson($releases, 'listHardwareReleases') : $releases,
            'updateAllOffered' => ! $releases instanceof Refusal && array_filter($releases, static fn (HardwareRelease $release): bool => $release->inUse) !== [],
            'now' => $this->clock->now(),
            'bar' => $bar,
            'kept' => $query->withoutPage(),
            'from' => $bar->from,
            'plainHttpOn' => self::plainHttpOn($askedPlainHttp),
        ])->render());
    }

    /**
     * Whether plain HTTP for legacy hardware is on (SEC-68), asked only of a person who may read settings.
     *
     * @param  ?PendingCall<Setting>  $asked  The setting, asked; null where it was not.
     * @return ?bool Null where it is not read, or its read is refused.
     */
    private static function plainHttpOn(?PendingCall $asked): ?bool
    {
        $setting = $asked?->answer();

        return $setting === null || $setting instanceof Refusal ? null : $setting->value === true;
    }
}
