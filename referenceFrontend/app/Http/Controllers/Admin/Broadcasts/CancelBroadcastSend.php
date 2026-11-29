<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\BroadcastStatus;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/broadcasts/{broadcastId}/send`: Cancel send, the page's one act where Save would stand, from its box that asks first
 * (docs/design.md MSG-4, MSG-5, cancelBroadcastSend). Before the send starts the broadcast is a draft again; once
 * it started, those not yet sent to are not sent to, and it reads canceled. Either way the browser goes
 * back to the page, keeping the place it was opened from, which redraws its head, its fields and its results
 * in place; a refusal is said under the head, in the API's words.
 */
final readonly class CancelBroadcastSend
{
    /** The form's name on its page. */
    public const string FORM = 'cancelSend';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The broadcast's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): RedirectResponse
    {
        $page = $this->urls->route('admin.broadcasts.show', ['broadcastId' => $broadcastId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelBroadcastSend', self::FORM, $page);
        }
        $canceled = $this->api->cancelBroadcastSend($broadcastId, $etag);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelBroadcastSend', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $canceled->status === BroadcastStatus::Draft
            ? 'The send was canceled. The broadcast is a draft again.'
            : 'The send was stopped.');
    }
}
