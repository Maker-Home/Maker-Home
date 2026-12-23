<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\ApiPool;
use App\ApiClient\MailingListView;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\PooledReader;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * Reads what the card a visitor joins a mailing list from draws ({@see JoinCard}): the lists open to the public,
 * from one call of listMailingLists that keeps the lists that take a sign-up, and what the last press of the card
 * left in this browser's session.
 *
 * The card is drawn where a list is open to the public, or where the last press asked for the email that confirms;
 * otherwise there is no card.
 */
final class JoinCards implements PooledReader
{
    /** @var ?PendingCall<mixed> The lists' call, added to the pool the first time. */
    private ?PendingCall $listed = null;

    /** The most lists read: one page, the largest the API gives. A list is opened to the public one at a time by an admin. */
    private const int MOST = 200;

    /** What the page of its own says where the lists cannot be read and the server gave no words. */
    public const string UNREADABLE = 'The mailing lists could not be read. Try again in a minute.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is noted.
     * @param  IdempotencyKeys  $keys  The form's key.
     * @param  AdminFeedback  $feedback  Whether the last press asked for the email.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
        private readonly LoggerInterface $log,
        private readonly IdempotencyKeys $keys,
        private readonly AdminFeedback $feedback,
    ) {}

    /**
     * Ask for the lists open to the public in the request's pool, once, so the page sends the call with
     * its other reads; {@see self::lists()} asks where the page did not.
     */
    #[\Override]
    public function ask(): void
    {
        $this->listed();
    }

    /**
     * The lists' call, added to the pool the first time.
     *
     * @return PendingCall<mixed>
     */
    private function listed(): PendingCall
    {
        return $this->listed ??= $this->pool->listMailingLists(takesSignUps: true, limit: self::MOST);
    }

    /**
     * The lists open to the public.
     *
     * @return list<MailingListView>|string The lists, as the server orders them; where they cannot be
     *                                      read, the server's words for why, or {@see self::UNREADABLE}.
     */
    public function lists(): array|string
    {
        try {
            $result = $this->listed()->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The mailing lists open to the public could not be read', ['reason' => $failure->getMessage()]);

            return self::UNREADABLE;
        }
        if ($result instanceof Refusal) {
            return $this->refusals->forPerson($result, 'listMailingLists')->message;
        }

        return $result->items;
    }

    /**
     * The card, from the lists read.
     *
     * @param  Request  $request  The page's request, with what the last press of the card left.
     * @param  list<MailingListView>  $lists  The lists open to the public.
     * @param  string  $from  The page it is drawn on: {@see JoinCard::FROM_HOME} or {@see JoinCard::FROM_PAGE}.
     * @param  ?string  $asked  The list the page's address chooses (`?list=`); null for none.
     * @return ?JoinCard Null where no list is open to the public and nothing was just asked.
     */
    public function card(Request $request, array $lists, string $from, ?string $asked = null): ?JoinCard
    {
        $sent = $this->feedback->kept(JoinCard::PART) !== null;
        if ($lists === [] && ! $sent) {
            return null;
        }
        $ids = array_map(static fn (MailingListView $list): string => $list->id, $lists);
        $old = $request->old(JoinCard::LIST);
        $chosen = is_string($old) ? $old : $asked;

        return new JoinCard(
            $lists,
            $chosen !== null && in_array($chosen, $ids, true) ? $chosen : null,
            $this->keys->forForm($request, JoinCard::FORM),
            $from,
            $sent,
            FormFaults::fromSession($request->session()),
        );
    }
}
