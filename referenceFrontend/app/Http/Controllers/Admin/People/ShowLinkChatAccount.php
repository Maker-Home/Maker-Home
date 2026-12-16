<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\ChatTransport;
use App\ApiClient\ChatTransportList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/chat-accounts/new`: Link chat account (docs/design.md SLK-2), opened from the
 * Channels card of the Messages section of the person's page in a modal and a page of its own with script off: the chat
 * service and the account's id on it ({@see TieChatAccount}). The chat services are read when the form
 * opens (listChatTransports, to the end of its pages), and only those that take a link now are offered,
 * each named with the account it replaces where the person has one there. The person is read for their
 * name and their chat accounts, and the form carries the person's version tag as this page read it
 * ({@see RecordTags}). Where no chat service takes a link, the page says so and draws no form.
 */
final readonly class ShowLinkChatAccount
{
    /** The form's name, for its refusal. */
    public const string FORM = 'chatAccount';

    /** The page's title. */
    public const string TITLE = 'Link chat account';

    /** How many chat services one call of the list reads: the largest page the API gives. */
    private const int TRANSPORTS = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the list's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId)->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $transports = $this->transports();
        $linked = [];
        foreach ($person->contactPoints ?? [] as $point) {
            if ($point->plugin !== null) {
                $linked[$point->plugin->id] = $point->address;
            }
        }

        return new Response($this->views->make('admin.people.linkChatAccount', [
            'person' => $person,
            'transports' => is_array($transports) ? array_values(array_filter($transports, static fn (ChatTransport $transport): bool => $transport->takesTies)) : [],
            'transportsRefusal' => $transports instanceof ShownRefusal ? $transports : null,
            'linked' => $linked,
            'etag' => RecordTags::forForm($request, self::FORM, $person->etag),
        ])->render());
    }

    /**
     * Every chat service listChatTransports gives, read to the end of its pages, or its refusal.
     *
     * @return list<ChatTransport>|ShownRefusal
     */
    private function transports(): array|ShownRefusal
    {
        $transports = [];
        $cursor = null;
        do {
            $listed = $this->pool->listChatTransports($cursor, self::TRANSPORTS)->answer();
            if (! $listed instanceof ChatTransportList) {
                return $this->refusals->forPerson($listed, 'listChatTransports');
            }
            $transports = [...$transports, ...$listed->items];
            $cursor = $listed->nextCursor;
        } while ($cursor !== null);

        return $transports;
    }
}
