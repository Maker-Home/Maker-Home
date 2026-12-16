<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/mailing-lists/new`: New mailing list (docs/design.md MSG-3, D317), a new record's page that is its
 * form, under the record head with Back alone to Mailing lists and Create where Save stands. It asks the list's
 * name, what it is for, its type, and for a computed list the people it follows ({@see MailingListChoices}),
 * or for a subscribed list whether the public may ask to join it. It carries the idempotency key its save
 * sends, kept after a sending whose outcome is not known ({@see IdempotencyKeys::forForm()}). A person who may
 * not make a list sees the fields and Create drawn disabled with the kit's words.
 */
final readonly class ShowMailingListForm
{
    /** The page's title. */
    public const string TITLE = 'New mailing list';

    /** The id of the page's form, which the head's Create sends. */
    public const string FORM_ID = 'mailingListNewForm';

    /**
     * @param  MailingListChoices  $choices  What a new list may follow.
     * @param  CurrentPerson  $person  Whether the person may make a list.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     */
    public function __construct(
        private MailingListChoices $choices,
        private CurrentPerson $person,
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $this->person->token();
        $sets = $this->choices->sets();

        return new Response($this->views->make('admin.mailingLists.new', [
            'sets' => $sets,
            'records' => $sets instanceof ShownRefusal ? [] : $this->choices->records($sets),
            'idempotencyKey' => $this->keys->forForm($request, SaveMailingList::FORM),
            'steps' => Steps::backAlone($this->urls->route(MailingListList::ROUTE), ListMailingLists::TITLE),
            'saveWhyOff' => $this->person->mayCall('createMailingList') ? null : NoPermission::WORDS,
        ])->render());
    }
}
