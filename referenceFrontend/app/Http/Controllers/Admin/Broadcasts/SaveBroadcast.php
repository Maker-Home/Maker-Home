<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/broadcasts` and `PATCH /admin/broadcasts/{broadcastId}`: make a broadcast, a draft, or change one, from its
 * form (docs/design.md MSG-4, createBroadcast, changeBroadcast), and go to its page: a new one's page is another
 * record, so the browser goes there; a change comes back to the page it was opened on, which the modal
 * redraws in place. A new one's form carries the idempotency key its page drew, so a second press makes
 * no second broadcast. A refusal goes back to the form in the API's words, with what was typed put back, and a
 * chat channel's fault, which the API names by its place in the list sent, marked on the row it came from.
 * A press of "+ Add channel" or a row's Remove sent with script off saves nothing and draws the form again
 * with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class SaveBroadcast
{
    /** The form's name on its page. */
    public const string FORM = 'broadcast';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the broadcast's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see BroadcastInput}), with a new one's `idempotencyKey` or a draft's tag it was drawn with.
     * @param  ?string  $broadcastId  The broadcast changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $broadcastId = null): RedirectResponse
    {
        $backTo = $broadcastId === null ? $this->urls->route('admin.broadcasts.create') : $this->urls->route('admin.broadcasts.edit', ['broadcastId' => $broadcastId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $input = BroadcastInput::fromRequest($request);
        if ($broadcastId === null) {
            $saved = $this->api->createBroadcast($input->toCreate(), FormInput::text($request, IdempotencyKeys::FIELD));
        } else {
            $etag = RecordTags::sent($request);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'changeBroadcast', self::FORM, $backTo);
            }
            $saved = $this->api->changeBroadcast($broadcastId, $input->toChange(), $etag);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, ChangeNotification::fieldsOfTheForm($saved, $input->placeRows()), $broadcastId === null ? 'createBroadcast' : 'changeBroadcast', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.broadcasts.show', ['broadcastId' => $saved->id]), $broadcastId === null
            ? $saved->name.' was saved as a draft.'
            : $saved->name.' was saved.');
    }
}
