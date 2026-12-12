<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/broadcasts/{broadcastId}`: Delete a draft, from the box in More on its page that asks first
 * (docs/design.md MSG-4, removeBroadcast), and go back to the list: to the list as the page was opened from it,
 * its filter kept, where it was, or else to Broadcasts, never to the page of the broadcast deleted. A broadcast
 * with a message on record, a test among them, is kept: the API's refusal is said under the page's head, in
 * its words, the page keeping the place it was opened from.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RemoveBroadcast
{
    /** The form's name on its page. */
    public const string FORM = 'remove';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The list and the broadcast's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Delete it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): RedirectResponse
    {
        $page = $this->urls->route('admin.broadcasts.show', ['broadcastId' => $broadcastId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removeBroadcast', self::FORM, $page);
        }
        $removed = $this->api->removeBroadcast($broadcastId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeBroadcast', self::FORM, $page);
        }

        $list = $this->urls->route(BroadcastsList::ROUTE, [], false);
        $back = OpenedFrom::afterGone($request, $list);

        return $this->outcome->to($this->urls->to(parse_url($back, PHP_URL_PATH) === $list ? $back : $list));
    }
}
