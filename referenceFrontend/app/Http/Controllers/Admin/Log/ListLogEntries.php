<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Log;

use App\ApiClient\ApiClient;
use App\ApiClient\LogEntryList;
use App\ApiClient\LogLevel;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/log`: the stored log searched (listLogEntries, docs/design.md LOG-4, LOG-1, LOG-2, R107)
 * by time, by request id, by person, by a line's own id (the address a link to one line opens, each
 * line's time linking to it) and by level (that level and above), a page at a time by the API's
 * cursor, without access to the server. Reading it asks for a reauthentication given in the last few
 * minutes: when the API says one is needed, the page is drawn refused, with its status, under the
 * dialog that confirms it is you, whose answer opens this page again with the same search. Times are
 * typed and shown in the organization's time zone.
 */
final readonly class ListLogEntries
{
    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['from', 'to', 'requestId', 'personId', 'id', 'level'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  SystemScreenAnswers  $answers  Asks for the reauthentication when the API needs one.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page, or the way to the reauthentication it needs.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $moments = $this->time->typedMoments($filters, ['from', 'to']);
        $list = $moments instanceof ShownRefusal ? $moments : $this->api->listLogEntries(
            $moments['from'] ?? null,
            $moments['to'] ?? null,
            $filters['requestId'] ?? null,
            $filters['personId'] ?? null,
            $filters['id'] ?? null,
            LogLevel::tryFrom($filters['level'] ?? ''),
            $cursor,
        );
        $refused = match (true) {
            $list instanceof ShownRefusal => $list,
            $list instanceof Refusal => $this->refusals->forPerson($list, 'listLogEntries'),
            default => null,
        };
        if ($refused !== null && $refused->code === RefusalCode::ReauthenticationNeeded->value) {
            $toReauthentication = $this->answers->reauthenticationForPage($refused, 'listLogEntries', [], $request);
            if ($toReauthentication instanceof RedirectResponse) {
                return $toReauthentication;
            }
            $refused = $toReauthentication;
        }

        return new Response($this->views->make('admin.log.index', [
            'entries' => $list instanceof LogEntryList ? $list->items : [],
            'filters' => $filters,
            'levels' => LogLevel::cases(),
            'listRefusal' => $refused,
            'next' => $list instanceof LogEntryList && $list->nextCursor !== null ? $this->urls->route('admin.log', [...$filters, 'cursor' => $list->nextCursor]) : null,
            'first' => $cursor === null ? null : $this->urls->route('admin.log', $filters),
            'zone' => $this->time->zone(),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
