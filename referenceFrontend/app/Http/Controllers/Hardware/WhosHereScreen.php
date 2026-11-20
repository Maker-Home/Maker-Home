<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Hardware\HardwareApi;
use App\Support\Hardware\HardwareKeys;
use App\Support\Hardware\PresenceWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * The who's-here screen (docs/design.md HW-10, SEC-67, HW-7): everyone on the roster of who is in the
 * building, by the name the server answered and in its order, read from every page of `listPresences`
 * through the hardware's own client, up to {@see MOST_PAGES} pages. It draws exactly what the server
 * answered: the count is the rows, and nothing else of a person is drawn, no time, no area, no picture
 * and no link. The organization's name and time zone are read through the same client, so no call of the
 * page carries a person's token.
 *
 * The page reads itself again every half of the hardware's pace as the server answers it, or of
 * {@see DEFAULT_PACE_SECONDS} where the server has not answered one yet, so the read is also the
 * hardware's heartbeat. The part that reads is the line under the roster ({@see STATUS}), which names the
 * roster ({@see ROSTER}) and the time of the last read answered ({@see TIME}) as the parts its answer
 * redraws. A load of the whole page always draws all three. The moment of each read answered is kept
 * beside the key. A read again that fails within {@see STALE_SECONDS} of that moment draws the line alone,
 * saying the roster was not updated, so the names drawn stay and the time keeps the last read answered.
 * Once that moment is older, or where no read was answered yet, a read that fails draws the roster with
 * no names, in the server's words, and the time with its day where it is not today: a name never stays on
 * the wall as current. An answer of `noCredential` forgets the key, and the browser goes to the set-up
 * page, which the part's read follows as a page.
 */
final readonly class WhosHereScreen implements HardwareScreen
{
    /** The part that holds the count and the names. */
    public const string ROSTER = 'presenceRoster';

    /** The part that says whether the last read was answered, which reads itself again. */
    public const string STATUS = 'presenceStatus';

    /** The part that holds the time of the last read that was answered. */
    public const string TIME = 'presenceTime';

    /** The most pages of the roster read for one drawing. */
    public const int MOST_PAGES = 25;

    /** The pace the screen reads at, in seconds, where the server has not answered the hardware's pace yet. */
    public const int DEFAULT_PACE_SECONDS = 60;

    /**
     * How old the last read answered may be, in seconds, before the names are cleared: by the server's
     * answer to a read that fails, and by the page itself where no answer comes (data-mh-good-for).
     */
    public const int STALE_SECONDS = 300;

    /** The people on one page read: the largest page the API gives. */
    private const int PAGE_SIZE = 200;

    /** How the time of a read of today is shown, in the organization's time zone. */
    private const string TIME_SHOWN = 'H:i';

    /** How the time of a read of another day is shown, with its day. */
    private const string DAY_AND_TIME_SHOWN = 'D j M, H:i';

    /** The operation the roster is read by. */
    private const string OPERATION = 'listPresences';

    /** The header of a part's own read of the page (public/assets/parts.js). */
    private const string READ_AGAIN_HEADER = 'MH-Read-Again';

    /**
     * @param  HardwareApi  $hardware  Forgets the key the server no longer takes.
     * @param  HardwareKeys  $keys  The moment of the last read answered.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  ClockInterface  $clock  The moment of the read.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The addresses the browser is sent to.
     * @param  Request  $request  Whether the page is read whole or by its part.
     */
    public function __construct(
        private HardwareApi $hardware,
        private HardwareKeys $keys,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Factory $views,
        private UrlGenerator $urls,
        private Request $request,
    ) {}

    /**
     * The screen.
     *
     * @param  ApiClient  $api  The hardware's client.
     * @param  ?int  $pace  The hardware's pace in seconds.
     * @param  ?Refusal  $unread  The refusal of the hardware's read of itself, if it was refused.
     */
    #[\Override]
    public function draw(ApiClient $api, ?int $pace, ?Refusal $unread): Response|RedirectResponse
    {
        $refused = $unread;
        $operation = 'readCurrentIntegrationKey';
        $names = [];
        $more = false;
        if ($refused === null) {
            $operation = self::OPERATION;
            $cursor = null;
            $pages = 0;
            do {
                $page = $api->listPresences(cursor: $cursor, limit: self::PAGE_SIZE);
                if ($page instanceof Refusal) {
                    if ($this->hardware->forgetsOn($page)) {
                        return new RedirectResponse($this->urls->route('hardware.setUp'), 303);
                    }
                    $refused = $page;
                    break;
                }
                foreach ($page->items as $presence) {
                    $names[] = $presence->name;
                }
                $cursor = $page->nextCursor;
                $pages++;
            } while ($cursor !== null && $pages < self::MOST_PAGES);
            $more = $refused === null && $cursor !== null;
        }
        $organization = new OrganizationTime($api);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($organization->zone());
        if ($refused === null) {
            $this->keys->noteRead($now->getTimestamp());
            $readAt = $now;
        } else {
            $kept = $this->keys->readAt();
            $readAt = $kept === null ? null : $now->setTimestamp($kept);
        }
        $stale = $readAt === null || $now->getTimestamp() - $readAt->getTimestamp() > self::STALE_SECONDS;

        return new Response($this->views->make('hardware.whosHereScreen', [
            'names' => $refused === null ? $names : null,
            'more' => $more,
            'refusal' => $refused === null ? null : $this->refusals->forPerson($refused, $operation),
            'drawsAll' => $refused === null || $stale || ! $this->request->headers->has(self::READ_AGAIN_HEADER),
            'readAgain' => max(1, intdiv($pace ?? self::DEFAULT_PACE_SECONDS, 2)),
            'status' => PresenceWords::updated($refused === null, $readAt !== null),
            'time' => $readAt === null ? '' : $readAt->format($readAt->format('Y-m-d') === $now->format('Y-m-d') ? self::TIME_SHOWN : self::DAY_AND_TIME_SHOWN),
            'siteName' => $organization->name(),
        ])->render());
    }
}
