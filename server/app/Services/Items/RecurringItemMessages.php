<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Http\Resources\Messages\MessageRecord;
use App\Models\Items\RecurringItem;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The messages sent to the holder about one holding of an extra item (docs/design.md SVC-14, SVC-15, MSG-8):
 * the notices of its take, its expiry and its ending, and the steps of the sequence that tells them to clear
 * its unit. Every one of them keeps the holding's id among its plain parameters, and they are read by it,
 * through an index kept to those notices. What is known of a message is its record: whether it was read is
 * not tracked.
 */
final readonly class RecurringItemMessages
{
    /** The notices to a holder, each of which keeps the holding's id. */
    public const array NOTICES = [
        RecurringItemNotices::TAKEN,
        RecurringItemNotices::UNIT_ASSIGNED,
        RecurringItemNotices::EXPIRING,
        RecurringItemNotices::EXPIRED,
        RecurringItemNotices::NO_LONGER_INCLUDED,
        RecurringItemNotices::UNIT_TO_CLEAR,
    ];

    /** The SQL of the holding's id a message keeps. */
    private const string HOLDING_ID = "((parameters::jsonb) ->> 'recurringItemId')";

    /**
     * @param  CursorPager  $pager  Pages a holding's messages.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * One page of the messages about a holding, the newest first, each with whom it went to. A message that
     * went to no person is left out by the query, before the page is cut.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     *
     * @throws \LogicException When a message's person is not on file, which its foreign key never allows.
     */
    public function page(RecurringItem $holding, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Message::query()->whereIn('notification_key', self::NOTICES)->whereRaw(self::HOLDING_ID.' = ?', [$holding->public_id])->whereNotNull('person_id')->orderByDesc('id');
        /** @var Page<Message>|Refusal $messages */
        $messages = $this->pager->page($query, $page);
        if ($messages instanceof Refusal) {
            return $messages;
        }
        $personKey = static fn (Message $message): int => $message->person_id ?? throw new \LogicException('The query keeps messages to a person.');
        $keys = array_values(array_unique(array_map($personKey, $messages->items)));
        $people = $keys === [] ? [] : Person::query()->whereIn('id', $keys)->pluck('public_id', 'id')->all();
        $records = [];
        foreach ($messages->items as $message) {
            $person = PublicId::fromText((string) ($people[$personKey($message)] ?? ''));
            $records[] = MessageRecord::of($message, $person instanceof PublicId ? $person : throw new \LogicException('A message\'s person is always on file.'));
        }

        return $messages->withItems($records);
    }
}
