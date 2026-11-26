<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Http\Resources\Messages\MessageRecord;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;

/**
 * The messages sent about a case of a failed payment (docs/design.md PAY-26, MSG-8, R172): the steps of its
 * sequences, the reminders admins sent, and the final notice before grace ends, to the payer and to
 * everyone else on the plan. Every one of them keeps the case's id among its plain parameters, and they
 * are read by it, through an index kept to the notices of a case. What is known of a message is its
 * record: whether it was read is not tracked, so a case's link tells what can be known.
 */
final readonly class RecoveryCaseMessages
{
    /** The notices that are about one case, each of which keeps the case's id. */
    public const array NOTICES = [RecoveryNotices::PAYMENT_FAILED, RecoveryNotices::PAYMENT_PROBLEM, RecoveryNotices::FINAL_NOTICE, RecoveryNotices::FINAL_NOTICE_HOUSEHOLD];

    /** The SQL of the case's id a message keeps. */
    private const string CASE_ID = "((parameters::jsonb) ->> 'caseId')";

    /**
     * @param  CursorPager  $pager  Pages a case's messages.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * One page of the messages about a case, the newest first, each with whom it went to. A message that
     * went to no person, a channel's alone, is left out by the query, before the page is cut.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<MessageRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     *
     * @throws \LogicException When a message's person is not on file, which its foreign key never allows.
     */
    public function page(RecoveryCase $case, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Message::query()->whereIn('notification_key', self::NOTICES)->whereRaw(self::CASE_ID.' = ?', [$case->public_id])->whereNotNull('person_id')->orderByDesc('id');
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

        return new Page($records, $messages->nextCursor);
    }

    /**
     * When the newest message about each of some cases was made, read for them all in one statement.
     *
     * @param  list<string>  $caseIds  The cases' public ids.
     * @return array<string, CarbonImmutable> By the case's public id; a case with none is left out.
     */
    public function lastOf(array $caseIds): array
    {
        if ($caseIds === []) {
            return [];
        }
        $last = [];
        foreach (Message::query()->whereIn('notification_key', self::NOTICES)->whereIn(new Expression(self::CASE_ID), $caseIds)
            ->groupByRaw(self::CASE_ID)->selectRaw(self::CASE_ID.' as case_id, max(created_at) as at')->toBase()->get() as $row) {
            $last[(string) $row->case_id] = CarbonImmutable::parse((string) $row->at)->utc();
        }

        return $last;
    }

    /**
     * When each message about each of some cases was made, the oldest first, read for them all in one
     * statement.
     *
     * @param  list<string>  $caseIds  The cases' public ids.
     * @return array<string, list<CarbonImmutable>> By the case's public id; a case with none is left out.
     */
    public function momentsOf(array $caseIds): array
    {
        if ($caseIds === []) {
            return [];
        }
        $moments = [];
        foreach (Message::query()->whereIn('notification_key', self::NOTICES)->whereIn(new Expression(self::CASE_ID), $caseIds)
            ->orderBy('created_at')->orderBy('id')->selectRaw(self::CASE_ID.' as case_id, created_at as at')->toBase()->get() as $row) {
            $moments[(string) $row->case_id][] = CarbonImmutable::parse((string) $row->at)->utc();
        }

        return $moments;
    }
}
