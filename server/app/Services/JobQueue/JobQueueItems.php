<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\JobQueue\JobQueueItemState;
use App\Enums\WorkingTable;
use App\Jobs\Imports\RunImport;
use App\Services\Audit\WorkingStore;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\SectionPager;
use App\Support\JobQueue\LongQueue;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\JobQueue\QueueItem;
use App\Support\JobQueue\UntakenJobs;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Failed\FailedJobProviderInterface;

/**
 * The items of the job queue, read from Laravel's own tables, `jobs` and `failed_jobs`, which Laravel
 * writes (docs/design.md section 5.5): the one place they are listed, found and tried again.
 *
 * An item is named by the id the queue wrote into its payload ({@see QueuedJobDetails}); a job without one
 * is not listed. A row of `jobs` is waiting, or running once a worker has taken it; a row of
 * `failed_jobs` is failed. Laravel deletes a job that is done, so none is ever listed as done. The list is
 * the failed items first, the newest first, then the queue in the order it is worked. Trying a failed
 * item again, where its work is still in the code and a worker takes its queue, removes its failed row,
 * and only when that removed it pushes its payload back as it was, with
 * its attempts and error set back to none, both on the one database, so inside the operation's transaction
 * they happen together or not at all, and two retries of one item at once push it once; it keeps its id.
 *
 * A payload is never cast to JSON in the database: a job, or an object it carries, with a private or
 * protected property holds an escaped NUL, which PostgreSQL refuses in `json` and `jsonb`. The rows are
 * matched by the fixed text the facts block opens with ({@see QueuedJobDetails::opening()}) and read in
 * PHP. The error shown is the one the facts block keeps ({@see CountedFailedJobs}); the `exception`
 * column, Laravel's text with the values a statement bound, is never read.
 */
final readonly class JobQueueItems
{
    /** @var list<string> The characters LIKE treats as its own, with its escape character first. */
    private const array LIKE_SPECIAL = ['\\', '%', '_'];

    /** How many failed rows are read together when they are counted by type. */
    private const int BATCH = 500;

    /**
     * The most seconds a worker gives a job that declares no limit of its own: `queue:work`'s own, which
     * the workers' commands leave as it is.
     */
    public const int WORKER_TIMEOUT_SECONDS = 60;

    /** How long past its job's limit a claim is still a live worker's: the time the worker takes to stop it. */
    public const int CLAIM_GRACE_SECONDS = 30;

    /**
     * @param  WorkingStore  $store  Reads Laravel's tables.
     * @param  SectionPager  $pager  Pages the two tables as one list.
     * @param  QueueFactory  $queues  Pushes a job back.
     * @param  FailedJobProviderInterface  $failed  Laravel's store of failed jobs.
     * @param  int  $handOnSeconds  The default connection's `retry_after`: the seconds after which it hands
     *                              a claimed job to another worker.
     * @param  array<string, int>  $handOnByQueue  The same for each queue of another connection, by its name.
     * @param  list<string>  $servedQueues  The queues a worker takes from, as the workers are told: a failed
     *                                      item is tried again only onto one of them.
     */
    public function __construct(
        private WorkingStore $store,
        private SectionPager $pager,
        private QueueFactory $queues,
        private FailedJobProviderInterface $failed,
        private int $handOnSeconds,
        private array $handOnByQueue,
        public array $servedQueues,
    ) {}

    /**
     * Since when the job that has waited longest has been due on a queue no worker is taking (OPS-4,
     * R148): a job held back to be tried later is not due until its time. A worker's claim on a job is
     * judged by the job's own time limit, the one its payload names or else the worker's: within it, and
     * a short grace while the worker stops a job that ran over, a worker holds the job, and its queue has a
     * worker at it that is behind and has not stopped. Past it no worker holds the job, since a worker
     * ends a job at its limit, so a worker killed while holding one leaves a claim that marks no queue as
     * worked. Its job is due from the moment its connection hands it to another worker (`retry_after`),
     * which a restarted worker then takes: until then no worker could take it, and the stuck job watch
     * reports it, so a worker killed and restarted is never a queue with no worker. Null when no such job
     * waits.
     *
     * @param  CarbonImmutable  $now  The time now.
     */
    public function oldestUntakenSince(CarbonImmutable $now): ?CarbonImmutable
    {
        return $this->untaken($now)->oldestSince;
    }

    /**
     * The jobs no worker has taken, the one set the health address and the system's status both read
     * (OPS-4, ADM-17): every job not claimed, whether or not it carries the job's facts, and every claim
     * that has lapsed, its worker having stopped holding it. How long the longest of them has been due is
     * read as {@see oldestUntakenSince()} says, so the queue is stuck only while this set holds a job.
     * Two statements, whatever the queue holds.
     *
     * @param  CarbonImmutable  $now  The time now.
     */
    public function untaken(CarbonImmutable $now): UntakenJobs
    {
        $worked = [];
        $lapsed = [];
        foreach ($this->store->table(WorkingTable::Jobs)->whereNotNull('reserved_at')->get(['queue', 'reserved_at', 'payload']) as $claim) {
            $payload = json_decode((string) $claim->payload, true);
            $limit = is_array($payload) && is_int($payload['timeout'] ?? null) && $payload['timeout'] > 0 ? $payload['timeout'] : self::WORKER_TIMEOUT_SECONDS;
            $endsAt = (int) $claim->reserved_at + $limit + self::CLAIM_GRACE_SECONDS;
            $handedOnAt = (int) $claim->reserved_at + ($this->handOnByQueue[(string) $claim->queue] ?? $this->handOnSeconds);
            if ($endsAt > $now->getTimestamp()) {
                $worked[(string) $claim->queue] = true;
            } elseif ($handedOnAt <= $now->getTimestamp()) {
                $lapsed[] = ['queue' => (string) $claim->queue, 'since' => $handedOnAt];
            }
        }
        $unclaimed = $this->store->table(WorkingTable::Jobs)->whereNull('reserved_at');
        if ($worked === []) {
            $unclaimed->selectRaw('count(*) AS waiting, min(available_at) AS since');
        } else {
            $marks = implode(', ', array_fill(0, count($worked), '?'));
            $unclaimed->selectRaw("count(*) AS waiting, min(available_at) FILTER (WHERE queue NOT IN ({$marks})) AS since", array_keys($worked));
        }
        $row = $unclaimed->first();
        $count = is_object($row) ? (int) ($row->waiting ?? 0) : 0;
        $since = is_object($row) ? ($row->since ?? null) : null;
        $oldest = $since === null ? null : (int) $since;
        foreach ($lapsed as $claim) {
            if (! isset($worked[$claim['queue']]) && ($oldest === null || $claim['since'] < $oldest)) {
                $oldest = $claim['since'];
            }
        }

        return new UntakenJobs($count + count($lapsed), $oldest === null ? null : CarbonImmutable::createFromTimestampUTC($oldest));
    }

    /**
     * The jobs a worker has taken and holds now, the longest held first: each one's type, as the list of
     * items names it, the name it waits under in the job queue and when it was taken. A job that carries
     * no facts of the job queue is named by the type its class gives it.
     *
     * @return list<array{type: string, jobQueueName: string, takenAt: CarbonImmutable}>
     */
    public function held(): array
    {
        $held = [];
        foreach ($this->store->table(WorkingTable::Jobs)->whereNotNull('reserved_at')->orderBy('reserved_at')->orderBy('id')->get(['queue', 'reserved_at', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $details = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
            $displayName = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : 'job';
            $held[] = [
                'type' => $details->type ?? QueuedJobDetails::typeOf($displayName),
                'jobQueueName' => (string) $row->queue,
                'takenAt' => CarbonImmutable::createFromTimestampUTC((int) $row->reserved_at),
            ];
        }

        return $held;
    }

    /**
     * How many items have failed for good, in one statement.
     */
    public function failedCount(): int
    {
        return $this->withDetails($this->store->table(WorkingTable::FailedJobs), null)->count();
    }

    /**
     * The items failed for good now, for each type of work: how many, and when the first and the last of
     * them failed. Each row is matched and its payload's facts read as the list reads them, a batch at a
     * time; nothing else of the payload and nothing of the failure is read.
     *
     * @return list<array{type: string, failed: int, first: CarbonImmutable, last: CarbonImmutable}> By type.
     */
    public function failedByType(): array
    {
        $types = [];
        $rows = $this->withDetails($this->store->table(WorkingTable::FailedJobs), null)->select(['id', 'payload', 'failed_at']);
        foreach ($rows->lazyById(self::BATCH) as $row) {
            /** @var \stdClass $row */
            $payload = json_decode((string) ($row->payload ?? ''), true);
            $details = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
            if ($details === null) {
                continue;
            }
            $at = CarbonImmutable::parse((string) $row->failed_at, 'UTC');
            $seen = $types[$details->type] ?? null;
            $types[$details->type] = [
                'type' => $details->type,
                'failed' => ($seen['failed'] ?? 0) + 1,
                'first' => $seen === null || $at->lessThan($seen['first']) ? $at : $seen['first'],
                'last' => $seen === null || $at->greaterThan($seen['last']) ? $at : $seen['last'],
            ];
        }
        ksort($types, SORT_STRING);

        return array_values($types);
    }

    /**
     * One page of the items.
     *
     * @param  ?JobQueueItemState  $state  Only items in this state.
     * @param  ?string  $type  Only items of this type of work.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<QueueItem>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \LogicException When a row the list's query matched holds facts that cannot be read.
     */
    public function page(?JobQueueItemState $state, ?string $type, PageRequest $page): Page|Refusal
    {
        $sections = [];
        if ($state === null || $state === JobQueueItemState::Failed) {
            $sections[] = $this->withDetails($this->store->table(WorkingTable::FailedJobs), $type)->orderByDesc('id');
        }
        if ($state === null || $state === JobQueueItemState::Waiting || $state === JobQueueItemState::Running) {
            $queued = $this->withDetails($this->store->table(WorkingTable::Jobs), $type)->orderBy('id');
            if ($state === JobQueueItemState::Waiting) {
                $queued->whereNull('reserved_at');
            } elseif ($state === JobQueueItemState::Running) {
                $queued->whereNotNull('reserved_at');
            }
            $sections[] = $queued;
        }
        if ($sections === []) {
            return Page::empty($page);
        }
        $page = $this->pager->page($sections, $page);
        if ($page instanceof Refusal) {
            return $page;
        }
        $items = [];
        foreach ($page->items as $row) {
            $item = $row instanceof \stdClass ? $this->itemOf($row) : null;
            if ($item === null) {
                throw new \LogicException('A job the list matched by its facts carries no facts that can be read.');
            }
            $items[] = $item;
        }

        return $page->withItems($items);
    }

    /**
     * An item by its id.
     *
     * @param  string  $id  The id as a path gave it.
     */
    public function find(string $id): ?QueueItem
    {
        foreach ([WorkingTable::FailedJobs, WorkingTable::Jobs] as $table) {
            $rows = $this->store->table($table)->where('payload', 'like', '%'.self::likeText(QueuedJobDetails::opening($id)).'%')->get();
            foreach ($rows as $row) {
                $item = $this->itemOf($row);
                if ($item !== null && $item->details->id === $id) {
                    return $item;
                }
            }
        }

        return null;
    }

    /**
     * Try a failed item again: it waits in its queue from now, with no attempts behind it. An import run
     * waits on the connection and queue of import runs, whichever it failed on.
     *
     * An item whose work is no longer in the code, such as one failed under a name a rename took away,
     * would only fail again, and one whose queue no worker takes would wait for good: either stays failed,
     * and is refused before anything is removed. Otherwise its failed row is removed first, and the
     * payload pushed only when this call removed it: a second retry of the item at the same time waits on
     * the first's removal and then finds nothing to remove.
     *
     * @param  QueueItem  $item  The item the path named.
     * @return QueueItem|Refusal The item, waiting; a refusal with code `notFailed` for an item that is
     *                           waiting or running, or whose failed row another retry has just removed;
     *                           `notRunnable` for one whose work's class cannot be loaded or whose queue no
     *                           worker takes.
     *
     * @throws \JsonException When a failed row's payload is not JSON, which Laravel never writes.
     */
    public function retry(QueueItem $item): QueueItem|Refusal
    {
        $uuid = $item->state === JobQueueItemState::Failed ? $item->failedUuid : null;
        $row = $uuid === null ? null : $this->store->table(WorkingTable::FailedJobs)->where('uuid', $uuid)->first();
        $notFailed = new Refusal(
            RefusalCode::NotFailed,
            'Only a failed item is tried again.',
            'The item is waiting or running; only a failed item is tried again.',
        );
        if ($uuid === null || $row === null) {
            return $notFailed;
        }
        $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new \JsonException('A failed job keeps its payload as a JSON object.');
        }
        // An import run goes to the connection and queue of long jobs, wherever it failed: one that
        // failed on the default connection, before runs had their own, would there be handed to a second
        // worker part way through.
        $importRun = ($payload['displayName'] ?? null) === RunImport::class;
        $queue = $importRun ? LongQueue::CONNECTION : (string) $row->queue;
        $notRunnable = $this->notRunnable($payload, $queue);
        if ($notRunnable !== null) {
            return $notRunnable;
        }
        if (! $this->failed->forget($uuid)) {
            return $notFailed;
        }
        $payload['attempts'] = 0;
        if (isset($payload['retryUntil'])) {
            $payload['retryUntil'] = null;
        }
        $details = QueuedJobDetails::fromPayload($payload);
        if ($details !== null) {
            $payload[QueuedJobDetails::PAYLOAD_KEY] = $details->beforeFailure()->toArray();
        }
        $this->queues->connection($importRun ? LongQueue::CONNECTION : (string) $row->connection)
            ->pushRaw(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $queue);

        return $this->find($item->details->id) ?? throw new \LogicException('The item pushed back is not in the queue.');
    }

    /**
     * Why a failed item cannot be tried again, if it cannot: the class its payload runs, or the job it
     * carries, cannot be loaded, or the queue it would go back to is one no worker takes.
     *
     * @param  array<array-key, mixed>  $payload  The failed row's payload.
     * @param  string  $queue  The queue it would wait on.
     */
    private function notRunnable(array $payload, string $queue): ?Refusal
    {
        $handler = is_string($payload['job'] ?? null) ? explode('@', $payload['job'])[0] : '';
        $command = is_array($payload['data'] ?? null) ? ($payload['data']['commandName'] ?? null) : null;
        if (! class_exists($handler) || ($command !== null && (! is_string($command) || ! class_exists($command)))) {
            return new Refusal(
                RefusalCode::NotRunnable,
                'This item names work that is no longer in the system, so it would only fail again. It stays failed.',
                'The class the failed job runs cannot be loaded.',
            );
        }
        if (! in_array($queue, $this->servedQueues, true)) {
            return new Refusal(
                RefusalCode::NotRunnable,
                "This item's queue, {$queue}, is one no worker takes, so it would wait for good. It stays failed.",
                'No worker takes the queue the failed job would go back to.',
            );
        }

        return null;
    }

    /**
     * A table's rows that carry the queue's facts, of one type if asked: a payload that is a JSON object,
     * whose facts block opens with an id of an item's length and a type after it, matched as text. The
     * type follows the id, each of whose characters LIKE's `_` stands for, and is matched as JSON writes it,
     * with a slash escaped (Laravel's push) or not (a failed row and a retry, written here). `IS JSON`
     * only parses the text, so a payload that holds an escaped NUL is matched as any other.
     *
     * @param  Builder  $table  `jobs` or `failed_jobs`.
     * @param  ?string  $type  The type, or null for every one.
     *
     * @throws \JsonException Never: a type is text.
     */
    private function withDetails(Builder $table, ?string $type): Builder
    {
        $table->whereRaw('payload IS JSON OBJECT');
        $patterns = [];
        foreach ([JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES] as $flags) {
            $typeText = $type === null ? '"' : json_encode($type, $flags | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $text = QueuedJobDetails::opening(str_repeat("\0", QueuedJobDetails::ID_LENGTH)).',"type":'.$typeText;
            $patterns[] = '%'.str_replace("\0", '_', self::likeText($text)).'%';
        }

        return $table->where(static function (Builder $either) use ($patterns): void {
            foreach (array_unique($patterns) as $pattern) {
                $either->orWhere('payload', 'like', $pattern);
            }
        });
    }

    /**
     * Text to be matched as itself inside a LIKE pattern.
     *
     * @param  string  $text  The text.
     */
    private static function likeText(string $text): string
    {
        return str_replace(self::LIKE_SPECIAL, array_map(static fn (string $special): string => '\\'.$special, self::LIKE_SPECIAL), $text);
    }

    /**
     * An item from a row of either table.
     *
     * @param  \stdClass  $row  The row.
     */
    private function itemOf(\stdClass $row): ?QueueItem
    {
        $payload = json_decode((string) ($row->payload ?? ''), true);
        $details = is_array($payload) ? QueuedJobDetails::fromPayload($payload) : null;
        if (! is_array($payload) || $details === null) {
            return null;
        }
        $createdAt = is_int($payload['createdAt'] ?? null) ? $payload['createdAt'] : (int) ($row->created_at ?? 0);
        if (isset($row->uuid)) {
            return new QueueItem(
                $details,
                JobQueueItemState::Failed,
                $details->attempts ?? 0,
                null,
                $details->lastError,
                CarbonImmutable::createFromTimestampUTC($createdAt)->toDateTimeImmutable(),
                (string) $row->uuid,
            );
        }
        $running = $row->reserved_at !== null;

        return new QueueItem(
            $details,
            $running ? JobQueueItemState::Running : JobQueueItemState::Waiting,
            (int) $row->attempts,
            $running ? null : CarbonImmutable::createFromTimestampUTC((int) $row->available_at)->toDateTimeImmutable(),
            null,
            CarbonImmutable::createFromTimestampUTC($createdAt)->toDateTimeImmutable(),
            null,
        );
    }
}
