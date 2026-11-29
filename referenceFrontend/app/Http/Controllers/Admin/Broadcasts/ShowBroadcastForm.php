<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/broadcasts/new`: New broadcast (docs/design.md MSG-4, MSG-5, D317), a new record's page that is
 * its form, under the record head with Back alone to Broadcasts and Create where Save stands: the broadcast's
 * sections Message and Send to, as a draft's page draws them, empty, with what they choose from
 * ({@see BroadcastFormChoices}). Where the person may not make broadcasts the fields and Create are drawn
 * disabled with the kit's words. It carries the idempotency key its Create sends ({@see SaveBroadcast}), so a
 * second press makes no second broadcast; after a refusal the page is drawn again with what was typed and the
 * key that was sent, so a press after an outcome not known repeats that sending.
 */
final readonly class ShowBroadcastForm
{
    /** The id of the page's form, which the head's Create sends. */
    public const string FORM_ID = 'broadcastNewForm';

    /** The page's title. */
    public const string TITLE = 'New broadcast';

    /**
     * @param  BroadcastFormChoices  $choices  The mailing lists and the chat services the fields choose from.
     * @param  CurrentPerson  $person  Whether the person may make broadcasts.
     * @param  IdempotencyKeys  $keys  The page's idempotency key.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private BroadcastFormChoices $choices,
        private CurrentPerson $person,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        return new Response($this->views->make('admin.broadcasts.new', [
            ...$this->choices->read(),
            'steps' => Steps::backAlone($this->urls->route(BroadcastsList::ROUTE), ListBroadcasts::TITLE),
            'saveWhyOff' => $this->person->mayCall('createBroadcast') ? null : NoPermission::WORDS,
            'idempotencyKey' => $this->keys->forForm($request, SaveBroadcast::FORM),
        ])->render());
    }
}
