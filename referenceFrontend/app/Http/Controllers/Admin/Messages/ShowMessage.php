<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Messages;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationMessageList;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Portal\MessageThread;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/messages/{messageId}`: one message as it was sent (docs/design.md MSG-8, EVT-46, readMessage,
 * W-142), opened from a row of the Messages page or of a person's Messages card in the window, and a page of its
 * own with script off. It is read whole: who it is from, whom it went to, its channel, when it was sent, its
 * status, its notification and its broadcast, and its text as plain text, or "Not kept." for a message whose
 * content is not kept. A message of a registration's thread shows the whole conversation under it, read once the
 * message is given (listEventRegistrationMessages), newest first; where the person may not read it, its refusal
 * stands in its place. It changes nothing.
 */
final readonly class ShowMessage
{
    /** The page's title where the message has none of its own. */
    public const string TITLE = 'Message';

    /** The most messages of a thread the window shows, the largest page its list gives. */
    private const int THREAD = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal of the message.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the thread fit to show.
     * @param  OrganizationTime  $time  The organization's time zone, in which the thread's moments are said.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $messageId  The message's id, from the path.
     */
    public function __invoke(Request $request, string $messageId): Response
    {
        $this->access->token();
        $message = $this->pool->readMessage($messageId)->answer();
        if ($message instanceof Refusal) {
            return $this->pages->refusedPage($message, 'readMessage', self::TITLE);
        }
        $thread = null;
        if ($message->eventRegistrationId !== null) {
            $read = $this->pool->listEventRegistrationMessages($message->eventRegistrationId, limit: self::THREAD)->answer();
            $thread = $read instanceof RegistrationMessageList
                ? MessageThread::rows($read->items, null, $this->time->zone())
                : $this->refusals->forPerson($read, 'listEventRegistrationMessages');
        }

        return new Response($this->views->make('admin.messages.show', [
            'message' => $message,
            'thread' => $thread,
        ])->render());
    }
}
