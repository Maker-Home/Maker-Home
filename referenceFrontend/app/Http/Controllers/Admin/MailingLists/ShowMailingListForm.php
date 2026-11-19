<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/mailingLists/new` and `GET /admin/mailingLists/{mailingListId}/edit`: the form that makes
 * a mailing list or changes one (docs/design.md MSG-3). A new one asks its name, what it is for, its type,
 * and for a computed list the people it follows ({@see MailingListChoices}), or for a subscribed list
 * whether the public may ask to join it, and carries the idempotency key its save sends. A change asks
 * the name, what it is for, and for a subscribed list whether the public may ask to join it; the type and
 * the people are fixed once made. The list and the list's page open it in a modal, and it is a page of
 * its own with script off.
 */
final readonly class ShowMailingListForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  MailingListChoices  $choices  What a new list may follow.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     */
    public function __construct(
        private ApiClient $api,
        private MailingListChoices $choices,
        private AdminAnswers $pages,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  ?string  $mailingListId  The list changed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $mailingListId = null): Response
    {
        if ($mailingListId !== null) {
            $list = $this->api->readMailingList($mailingListId);
            if ($list instanceof Refusal) {
                return $this->pages->refusedPage($list, 'readMailingList', 'Edit the mailing list');
            }

            return new Response($this->views->make('admin.mailingLists.form', [
                'list' => $list, 'sets' => [], 'records' => [], 'idempotencyKey' => null,
            ])->render());
        }
        $sets = $this->choices->sets();

        return new Response($this->views->make('admin.mailingLists.form', [
            'list' => null,
            'sets' => $sets,
            'records' => $sets instanceof ShownRefusal ? [] : $this->choices->records($sets),
            'idempotencyKey' => $this->keys->forForm($request, SaveMailingList::FORM),
        ])->render());
    }
}
