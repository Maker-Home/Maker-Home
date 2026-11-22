<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

use App\ApiClient\ApiClient;
use App\ApiClient\BlastChannel;
use App\ApiClient\ClosureAnnouncementInputChannels;
use App\ApiClient\MessageTransport;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/announcements/new`: the form of a new announcement (docs/design.md MSG-12): its title; its
 * body, with the marks it may use; Starts, filled with now in the organization's time to the minute, with
 * the value it was drawn with beside it; Ends, empty; Website, Everyone or Signed in only, Signed in only
 * chosen; and Send to: each message transport that is on, by its name, as `listMessageTransports` answers,
 * with a tick for email and for text where it carries them, and for one that posts to shared places a tick
 * for each place `listSharedPlaces` lists now and, under Persistent places, a tick for each of those it
 * lists with a `persistentMost` ({@see AnnouncementTransport}). Where the transports, or one transport's
 * places, cannot be read, the form says so in the server's words in their place and the rest of it still
 * works. The form carries one idempotency key, which its confirm carries on to the press that posts, so a
 * second press posts nothing. Post opens the confirm ({@see ReviewAnnouncement}). The list opens it in a
 * modal, and it is a page of its own with script off. The confirm's Back, and a fault the confirm found in
 * Starts or Ends, draw it again with what was typed and the key it had.
 */
final readonly class ShowAnnouncementForm
{
    /** The most message transports read: more than any installation has. */
    private const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as the form shows it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     * @param  ClockInterface  $clock  The moment Starts is filled with.
     * @param  OrganizationTime  $time  The organization's time, in which Starts is filled.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
        private ClockInterface $clock,
        private OrganizationTime $time,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $old = $request->old();

        return $this->page($request, is_array($old) && $old !== [] ? AnnouncementInput::fromFields($old) : null);
    }

    /**
     * The form, with the ticks as they were chosen and the key it carries.
     *
     * @param  Request  $request  The request.
     * @param  ?AnnouncementInput  $typed  What was typed and ticked, kept after a refusal or brought back from
     *                                     the confirm; null for a form opened afresh. Its key is kept where
     *                                     it was brought back, or where a refusal of this form was drawn,
     *                                     since a refused post is not kept by the server.
     */
    public function page(Request $request, ?AnnouncementInput $typed): Response
    {
        $refused = $request->session()->get(AdminFeedback::REFUSAL);
        $again = $request->isMethod('POST') || AdminFeedback::formOf(is_array($refused) ? $refused : null) === PostAnnouncement::FORM;
        $kept = $typed !== null && preg_match('/^[0-9a-f]{32}$/', $typed->idempotencyKey) === 1 && $again ? $typed->idempotencyKey : null;
        $transports = $this->api->listMessageTransports(null, self::MOST);
        $now = $this->time->forField($this->clock->now());

        return new Response($this->views->make('admin.announcements.form', [
            'typed' => $typed,
            'startsAt' => $typed === null ? $now : $typed->startsAt,
            'startsAtShown' => $typed === null ? $now : $typed->startsAtShown,
            'endsAt' => $typed === null ? '' : $typed->endsAt,
            'transports' => $transports instanceof Refusal ? [] : $this->transports($transports->items),
            'transportsRefused' => $transports instanceof Refusal ? $this->refusals->forPerson($transports, 'listMessageTransports') : null,
            'idempotencyKey' => $kept ?? $this->keys->forForm($request, PostAnnouncement::FORM),
        ])->render());
    }

    /**
     * Each transport as the form draws it: email and text under the first transport that carries each,
     * and the places of one that posts to them, read now, with those it lists as persistent.
     *
     * @param  list<MessageTransport>  $listed  The transports `listMessageTransports` answered.
     * @return list<AnnouncementTransport>
     */
    private function transports(array $listed): array
    {
        $drawn = [];
        $offered = [];
        foreach ($listed as $transport) {
            $channels = [];
            foreach (ClosureAnnouncementInputChannels::cases() as $channel) {
                if (in_array(BlastChannel::from($channel->value), $transport->channels, true) && ! in_array($channel, $offered, true)) {
                    $channels[] = $channel;
                    $offered[] = $channel;
                }
            }
            $places = null;
            $refused = null;
            $persistent = [];
            if (in_array(BlastChannel::ChatChannel, $transport->channels, true)) {
                $listedPlaces = $this->api->listSharedPlaces($transport->pluginId);
                if ($listedPlaces instanceof Refusal) {
                    $refused = $this->refusals->forPerson($listedPlaces, 'listSharedPlaces');
                } else {
                    $places = [];
                    foreach ($listedPlaces->items as $listedPlace) {
                        $place = new AnnouncementPlace($transport->pluginId, $listedPlace->place, $listedPlace->name, $transport->name);
                        $places[] = $place;
                        if ($listedPlace->persistentMost !== null) {
                            $persistent[] = ['place' => $place, 'most' => $listedPlace->persistentMost];
                        }
                    }
                }
            }
            if ($channels !== [] || $places !== null || $refused !== null) {
                $drawn[] = new AnnouncementTransport($transport->name, $channels, $places, $refused, $persistent);
            }
        }

        return $drawn;
    }
}
