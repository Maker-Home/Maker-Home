<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Notifications\Message;
use App\Services\People\PersonListing;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\MessageFilter;
use App\Support\People\PersonFilter;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The one query of the lists of messages (docs/design.md MSG-8, ADM-1, API-5): every message to a person, the
 * newest first, kept to a filter in the query itself, before the page is cut, so a page is never read and
 * thinned. A post to a shared place belongs to nobody and is no row of it. The source is the rule of
 * {@see MessageSources}; words are found in the recipient's name by the list of people's own search
 * ({@see PersonListing::query()}), so the two never part. The list of everyone's messages and the list of one
 * person's are this query, the second kept to its person.
 */
final readonly class MessageQuery
{
    /**
     * @param  MessageSources  $sources  The rule of a source.
     * @param  PersonListing  $people  The people a search finds.
     * @param  CursorPager  $pager  Pages the messages.
     */
    public function __construct(
        private MessageSources $sources,
        private PersonListing $people,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the messages a filter keeps, the newest first.
     *
     * @param  MessageFilter  $filter  What to keep to.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Message>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(MessageFilter $filter, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->query($filter);

        /** @var Page<Message>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The messages a filter keeps, the newest first, unpaged.
     *
     * @param  MessageFilter  $filter  What to keep to.
     * @return Builder<Message>
     */
    public function query(MessageFilter $filter): Builder
    {
        $query = Message::query()->whereNotNull('person_id')->orderByDesc('id');
        if ($filter->personKey !== null) {
            $query->where('person_id', $filter->personKey);
        }
        $this->sources->keepTo($query, $filter->sources);
        if ($filter->channels !== []) {
            $query->whereIn('channel', array_map(static fn (\BackedEnum $channel): string => (string) $channel->value, $filter->channels));
        }
        if ($filter->states !== []) {
            $query->whereIn('state', array_map(static fn (\BackedEnum $state): string => (string) $state->value, $filter->states));
        }
        if ($filter->from !== null) {
            $query->where('created_at', '>=', $filter->from);
        }
        if ($filter->before !== null) {
            $query->where('created_at', '<', $filter->before);
        }
        if ($filter->words !== []) {
            $query->whereIn('person_id', $this->people->query(new PersonFilter(words: $filter->words))->reorder()->select('id'));
        }

        return $query;
    }
}
