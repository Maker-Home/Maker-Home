<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/broadcasts`: make a broadcast, a draft, from New broadcast's Create (docs/design.md MSG-4,
 * createBroadcast), and go to its page, another record, so the browser goes there. It sends nothing to anyone.
 * The form carries the idempotency key its page drew, so a second press makes no second broadcast. A refusal
 * goes back to New broadcast in the API's words, with what was typed and the key that was sent put back, and a
 * chat channel's fault, which the API names by its place in the list sent, marked on the row it came from. A
 * press of "+ Add channel" or a row's Remove sent with script off saves nothing and draws the page again with
 * one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class SaveBroadcast
{
    /** The form's name on its page. */
    public const string FORM = 'broadcast';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  New broadcast and the broadcast's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Make it.
     *
     * @param  Request  $request  The form ({@see BroadcastInput}), with its `idempotencyKey`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.broadcasts.create');
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $input = BroadcastInput::fromRequest($request);
        $saved = $this->api->createBroadcast($input->toCreate(), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, ChangeNotification::fieldsOfTheForm($saved, $input->destinationRows()), 'createBroadcast', self::FORM, $backTo);
        }

        return $this->outcome->to($this->urls->route('admin.broadcasts.show', ['broadcastId' => $saved->id]));
    }
}
