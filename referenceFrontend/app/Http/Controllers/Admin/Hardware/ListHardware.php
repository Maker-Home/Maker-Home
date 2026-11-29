<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\HardwareRelease;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\HardwareReads;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/hardware`: the Hardware page (docs/design.md D38, R586, R576, INT-14): everything the
 * organization has attached or placed, by name, each with its type, its location, its status and when
 * it was last seen, its version, its screen and its demonstration. The pieces are read from `listHardware` a page at a
 * time, up to {@see HardwareReads::MOST_PAGES} pages; the page says so where more were left unread. While the page is
 * open, public/assets/parts.js reads it again every {@see READ_AGAIN_SECONDS} seconds, through this frontend, and
 * puts the new table in place of the old. Each piece's name leads to its page ({@see ShowHardware}), which is
 * its form and holds its acts, carrying the list's address, so that page steps through this list
 * ({@see HardwareList}); a row holds no act. A piece is added here, in a modal whose save redraws the list
 * ({@see LIST}).
 *
 * The releases hardware takes (HW-15) are read with the pieces, from `listHardwareReleases`, for the card
 * Releases under the list ({@see RELEASES}) and for Update all at the head of the page ({@see HEAD}), which
 * offers only a release some piece states it runs. The head is redrawn by each read of the list, so Update
 * all follows what the pieces state; the card is not read again, so a file chosen in its form stays, and
 * each press in it redraws the card and the list. A refusal of the read of the releases is drawn in the
 * card, and leaves the pieces drawn.
 */
final readonly class ListHardware
{
    /** The part of the page that holds the pieces, which reads itself again and which every press on the page redraws. */
    public const string LIST = 'hardwareList';

    /** The seconds between two reads of the page while it is open. */
    public const int READ_AGAIN_SECONDS = 5;

    /** The head of the page, which holds Update all and which every read of the list redraws. */
    public const string HEAD = 'hardwareHead';

    /** The card of the releases, which each press in it redraws with the list. */
    public const string RELEASES = 'hardwareReleases';

    /** The parts a press on a release redraws: the card, the list whose orders a deleted release ends, and the head. */
    public const string RELEASE_PARTS = self::RELEASES.' '.self::LIST.' '.self::HEAD;

    /** The parts an order of an update redraws: the list and the head. */
    public const string ORDER_PARTS = self::LIST.' '.self::HEAD;

    /** What Upload, Delete, Install update and Install all updates say, drawn disabled, to a person who may not manage hardware. */
    public const string MANAGE_NOT_HELD = 'You need permission to manage this hardware';

    /** What Update all says, drawn disabled, where no piece states it runs any release on file. */
    public const string UPDATE_ONE_FIRST = 'Update one reader first';

    /**
     * @param  HardwareReads  $reads  The pieces and the releases.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A refused read of the releases, as the card says it.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address that a row's link carries.
     * @param  ClockInterface  $clock  Now, for how long ago each piece was last seen.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private HardwareReads $reads,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
        private ListRegistry $lists,
        private ListBars $bars,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $read = $this->reads->hardware();
        if ($read instanceof Refusal) {
            return $this->answers->refusedPage($read, 'listHardware', 'Hardware');
        }
        $hardware = $read['items'];
        $releases = $this->reads->releases();
        $list = $this->lists->named(HardwareList::ROUTE);

        return new Response($this->views->make('admin.hardware.index', [
            'hardware' => $hardware,
            'more' => $read['more'],
            'releases' => $releases instanceof Refusal ? $this->refusals->forPerson($releases, 'listHardwareReleases') : $releases,
            'updateAllOffered' => ! $releases instanceof Refusal && array_filter($releases, static fn (HardwareRelease $release): bool => $release->inUse) !== [],
            'now' => $this->clock->now(),
            'from' => $this->bars->from($list, ListReader::read($list, [])),
            'readAgain' => self::READ_AGAIN_SECONDS,
        ])->render());
    }
}
