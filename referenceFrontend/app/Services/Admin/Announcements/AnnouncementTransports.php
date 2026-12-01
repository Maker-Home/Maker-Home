<?php

declare(strict_types=1);

namespace App\Services\Admin\Announcements;

use App\ApiClient\AnnouncementChannel;
use App\ApiClient\ApiPool;
use App\ApiClient\BroadcastChannel;
use App\ApiClient\MessageTransport;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Announcements\AnnouncementPlace;
use App\Http\Controllers\Admin\Announcements\AnnouncementTransport;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The message transports as a form of an announcement's fields draws them (docs/design.md MSG-12): each
 * transport that is on, by its name, as `listMessageTransports` answers, with a tick for email and for
 * text under the first transport that carries each, and for one that posts to shared places a tick for
 * each place `listSharedPlaces` lists now and, under Persistent places, a tick for each of those it lists
 * with a `persistentMost` ({@see AnnouncementTransport}). Where one transport's places cannot be read, it
 * says so in the server's words in their place. The New announcement form and the closure's forms read
 * them here.
 */
final readonly class AnnouncementTransports
{
    /** The most message transports read: more than any installation has. */
    private const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as the form shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The transports, read now.
     *
     * @return list<AnnouncementTransport>|ShownRefusal The transports as the form draws them; the refusal
     *                                                  to list them, which the form shows in their place.
     */
    public function read(): array|ShownRefusal
    {
        $transports = $this->pool->listMessageTransports(null, self::MOST)->answer();

        return $transports instanceof Refusal ? $this->refusals->forPerson($transports, 'listMessageTransports') : $this->transports($transports->items);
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
            foreach (AnnouncementChannel::cases() as $channel) {
                if (in_array(BroadcastChannel::from($channel->value), $transport->channels, true) && ! in_array($channel, $offered, true)) {
                    $channels[] = $channel;
                    $offered[] = $channel;
                }
            }
            $places = null;
            $refused = null;
            $persistent = [];
            if (in_array(BroadcastChannel::ChatChannel, $transport->channels, true)) {
                $listedPlaces = $this->pool->listSharedPlaces($transport->pluginId)->answer();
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
