<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\ChatChannel;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\MailingLists\MailingListChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/directorySyncs/new`: the form that adds a directory sync (docs/design.md SLK-4). It reads the
 * chat services that sync channels ({@see DirectorySyncTransports}) and the channels they list
 * (listChatChannels, every page), and offers, for each service, its channels not synced yet, or a new
 * channel by its name, private or not; and the parts of the directory with the records a part names
 * ({@see MailingListChoices}). It carries the idempotency key its save sends. A refused read of the
 * services or of the channels is drawn with no form, and so is a site where no chat plugin that syncs
 * channels is enabled, saying so. Where the chat services hold more channels than one request reads, the
 * form says how many it shows. The Directory sync page opens it in a modal, and it is a page of its own
 * with script off. A course's page opens it with its part of the directory fixed to the people who
 * completed the course ({@see DirectorySyncInput::fixed()}).
 */
final readonly class ShowDirectorySyncForm
{
    /** The most pages of channels read before the form offers what it has. */
    private const int PAGES = 20;

    /**
     * @param  ApiClient  $api  The API.
     * @param  DirectorySyncTransports  $services  The chat services that sync channels.
     * @param  MailingListChoices  $choices  The sets of people and their records.
     * @param  RefusalsForPeople  $refusals  A refused read, as the form shows it.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private ApiClient $api,
        private DirectorySyncTransports $services,
        private MailingListChoices $choices,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left, and the part fixed in its query.
     */
    public function __invoke(Request $request): Response
    {
        $services = $this->services->all();
        if ($services instanceof ShownRefusal || $services === []) {
            return $this->noForm($services instanceof ShownRefusal ? $services : null);
        }
        $read = $this->chatChannels();
        if ($read instanceof ShownRefusal) {
            return $this->noForm($read);
        }
        $sets = $this->choices->sets();
        $records = $sets instanceof ShownRefusal ? [] : $this->choices->records($sets);

        return new Response($this->views->make('admin.directorySyncs.form', [
            'unread' => null, 'noService' => false,
            'services' => $services,
            'channels' => self::byService($services, $read['channels']),
            'channelsShown' => $read['shown'],
            'sets' => $sets,
            'records' => $records,
            'fixed' => DirectorySyncInput::fixed($request, $sets, $records),
            'idempotencyKey' => $this->keys->forForm($request, AddDirectorySync::FORM),
        ])->render());
    }

    /**
     * The form's page with no form: the refusal of a read it needs, or, with none, the sentence that no chat
     * plugin that syncs channels is enabled.
     *
     * @param  ?ShownRefusal  $unread  The refusal of the read of the services or the channels; null where no service syncs channels.
     */
    private function noForm(?ShownRefusal $unread): Response
    {
        return new Response($this->views->make('admin.directorySyncs.form', [
            'unread' => $unread, 'noService' => $unread === null,
            'services' => [], 'channels' => [], 'channelsShown' => null, 'sets' => [], 'records' => [], 'fixed' => null, 'idempotencyKey' => '',
        ])->render());
    }

    /**
     * The channels of each chat service that are not synced yet, by the service's plugin id.
     *
     * @param  list<DirectorySyncTransport>  $services  The chat services that sync channels.
     * @param  list<ChatChannel>  $channels  Every channel listChatChannels gave.
     * @return array<string, list<ChatChannel>>
     */
    private static function byService(array $services, array $channels): array
    {
        $by = [];
        foreach ($services as $service) {
            $by[$service->pluginId] = array_values(array_filter($channels, static fn (ChatChannel $channel): bool => $channel->pluginId === $service->pluginId && $channel->directorySyncId === null));
        }

        return $by;
    }

    /**
     * Every channel the chat plugins in use list, page after page, or the refusal of a read. The first read
     * asks for the list's total: where the API says the chat services hold more than it read
     * (totalSizeIsMore), `shown` is that total, the count of channels the list holds; otherwise null.
     *
     * @return array{channels: list<ChatChannel>, shown: ?int}|ShownRefusal
     */
    private function chatChannels(): array|ShownRefusal
    {
        $channels = [];
        $shown = null;
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $page = $this->api->listChatChannels(cursor: $cursor, limit: MailingListChoices::MOST, returnTotalSize: $read === 0 ? true : null);
            if ($page instanceof Refusal) {
                return $this->refusals->forPerson($page, 'listChatChannels');
            }
            if ($read === 0 && $page->totalSizeIsMore === true) {
                $shown = $page->totalSize;
            }
            array_push($channels, ...$page->items);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return ['channels' => $channels, 'shown' => $shown];
    }
}
