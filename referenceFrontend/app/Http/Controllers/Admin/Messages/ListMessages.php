<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Messages;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/messages`: the Messages page under Communications (docs/design.md MSG-8, ADM-1, listMessages,
 * W-142): a page of the API's list of every message sent to a person, the newest first, fifty at a time, each
 * with who it is from, whom it went to, its subject or its notification, its channel, when it was sent and its
 * status. It is drawn from what the list declares ({@see MessagesList}): its address is read by the list's
 * reader, and the API is asked with that. Over it stands the list's bar ({@see ListBars}) with the search,
 * Source, Channel, Status and When, a Person pill, and the three built-in views. An address the reader had to
 * mend is answered with a redirect to the address as mended. Each row's message opens in a window
 * ({@see ShowMessage}).
 */
final readonly class ListMessages
{
    /** The page's title. */
    public const string TITLE = 'Messages';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  MessagesList  $messages  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private MessagesList $messages,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the search, the filters, the open view and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(MessagesList::ROUTE, MessagesList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $messages = $this->messages->page($query);
        if ($messages instanceof Refusal) {
            return $this->pages->refusedPage($messages, MessagesList::OPERATION, self::TITLE);
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.messages.index', [
            'messages' => $messages,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render());
    }
}
