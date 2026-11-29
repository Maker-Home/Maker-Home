<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/broadcasts/{broadcastId}`: save a draft from its page by the head's Save (docs/design.md MSG-4,
 * changeBroadcast), with the version tag the page was drawn with, and come back to the page, which the press
 * redraws in place, keeping the place it was opened from. Save writes the draft and nothing else: it never
 * sends the broadcast or a test. A form sent as it was drawn (the hidden field {@see self::DRAWN}, as
 * {@see BroadcastInput::drawn()} writes it) calls nothing. A refusal, a change made since by someone else among
 * them, goes back to the page in the API's words, with what was typed put back, and a chat channel's fault,
 * which the API names by its place in the list sent, marked on the row it came from. A press of "+ Add channel"
 * or a row's Remove sent with script off saves nothing and draws the page again with one row more or one row
 * less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangeBroadcast
{
    /** The form's name on its page. */
    public const string FORM = 'broadcastChange';

    /** The hidden field of the fields as the page drew them. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The broadcast's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form ({@see BroadcastInput}), with the tag and the fields as drawn.
     * @param  string  $broadcastId  The broadcast's id, from the path.
     */
    public function __invoke(Request $request, string $broadcastId): RedirectResponse
    {
        $page = $this->urls->route('admin.broadcasts.show', ['broadcastId' => $broadcastId, ...OpenedFrom::kept($request)]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($rows !== null) {
            return $rows;
        }
        $input = BroadcastInput::fromRequest($request);
        if ($input->written() === FormInput::text($request, self::DRAWN)) {
            return $this->outcome->done($request, $page, 'Nothing was changed.');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeBroadcast', self::FORM, $page);
        }
        $saved = $this->api->changeBroadcast($broadcastId, $input->toChange(), $etag);
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, ChangeNotification::fieldsOfTheForm($saved, $input->placeRows()), 'changeBroadcast', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, $saved->name.' was saved.');
    }
}
