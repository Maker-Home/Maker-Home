<?php

declare(strict_types=1);

namespace App\Services\JobQueue;

use App\Support\Database\DatabaseFailure;
use App\Support\JobQueue\QueuedJobDetails;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Laravel's store of failed jobs, `failed_jobs`, with two things added to a failed job's payload details:
 * the attempts it had when it failed for good, since the database queue keeps them beside the payload and
 * the failed row keeps only the payload, and what it failed with, as a person may read it (docs/design.md
 * section 5.5, LOG-3). Everything else is the store's own.
 *
 * The failure a person reads is never Laravel's text in the `exception` column: that holds a failed
 * statement with its bound values, the connection's host, and the address an HTTP call was made to. It is
 * worded here ({@see describe()}): a database failure as {@see DatabaseFailure} describes it, an HTTP
 * client's failure by its status alone, and anything else by its message's first line, cut to a length.
 *
 * The job queue's service provider wraps Laravel's database store, the one the configuration names, in
 * this. The worker's listener tells it each job's attempts and failure as the job fails ({@see note()}),
 * before Laravel stores the job.
 */
final class CountedFailedJobs implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    /** How long a failure kept for a person is, in characters. */
    public const int ERROR_LENGTH = 500;

    /** @var array<string, array{int, string}> The attempts and the failure of each job failing now, by its Laravel uuid. */
    private array $failures = [];

    /**
     * @param  DatabaseUuidFailedJobProvider  $store  Laravel's store.
     */
    public function __construct(private readonly DatabaseUuidFailedJobProvider $store) {}

    /**
     * Note a failing job's attempts and failure, for its row.
     *
     * @param  string  $uuid  The job's Laravel uuid.
     * @param  int  $attempts  Its attempts.
     * @param  \Throwable  $failure  What it failed with.
     */
    public function note(string $uuid, int $attempts, \Throwable $failure): void
    {
        $this->failures[$uuid] = [$attempts, self::describe($failure)];
    }

    /**
     * A failure as a person may read it: its class and what it says, with no value a statement bound, no
     * host and no address.
     *
     * @param  \Throwable  $failure  What a job failed with.
     */
    public static function describe(\Throwable $failure): string
    {
        $said = match (true) {
            $failure instanceof RequestException => "The HTTP request was answered with status {$failure->response->status()}.",
            $failure instanceof HttpClientException, $failure instanceof ClientExceptionInterface => 'The HTTP request could not be made.',
            default => DatabaseFailure::describe($failure),
        };
        $line = trim((string) strtok($said, "\r\n"));

        return mb_substr($failure::class.($line === '' ? '' : ': '.$line), 0, self::ERROR_LENGTH);
    }

    /**
     * Store a failed job, with its attempts in its facts.
     *
     * @param  string  $connection  The connection's name.
     * @param  string  $queue  The queue's name.
     * @param  string  $payload  The job's payload, JSON text.
     * @param  \Throwable  $exception  What it failed with.
     * @return string|int|null The row's id.
     */
    #[\Override]
    public function log(mixed $connection, mixed $queue, mixed $payload, mixed $exception): string|int|null
    {
        $decoded = json_decode($payload, true);
        $uuid = is_array($decoded) && is_string($decoded['uuid'] ?? null) ? $decoded['uuid'] : null;
        $facts = is_array($decoded) ? QueuedJobDetails::fromPayload($decoded) : null;
        if ($uuid !== null && $facts !== null && isset($this->failures[$uuid])) {
            [$attempts, $lastError] = $this->failures[$uuid];
            $decoded[QueuedJobDetails::PAYLOAD_KEY] = $facts->withFailure($attempts, $lastError)->toArray();
            unset($this->failures[$uuid]);
            $payload = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        /** @var string|int|null */
        return $this->store->log($connection, $queue, $payload, $exception);
    }

    /**
     * The ids of the failed jobs.
     *
     * @param  ?string  $queue  Only this queue's, or null for every queue.
     * @return list<mixed>
     */
    #[\Override]
    public function ids(mixed $queue = null): array
    {
        /** @var list<mixed> */
        return $this->store->ids($queue);
    }

    /**
     * Every failed job.
     *
     * @return list<object>
     */
    #[\Override]
    public function all(): array
    {
        /** @var list<object> */
        return $this->store->all();
    }

    /**
     * One failed job.
     *
     * @param  string|int  $id  Its id.
     */
    #[\Override]
    public function find(mixed $id): ?object
    {
        /** @var ?object */
        return $this->store->find($id);
    }

    /**
     * Remove one failed job.
     *
     * @param  string|int  $id  Its id.
     */
    #[\Override]
    public function forget(mixed $id): bool
    {
        return (bool) $this->store->forget($id);
    }

    /**
     * Remove failed jobs.
     *
     * @param  ?int  $hours  Only those older than this many hours, or null for all.
     * @param  ?string  $queue  Only this queue's, or null.
     */
    #[\Override]
    public function flush(mixed $hours = null, mixed $queue = null): void
    {
        $this->store->flush($hours, $queue);
    }

    /**
     * How many failed jobs there are.
     *
     * @param  ?string  $connection  Only this connection's, or null.
     * @param  ?string  $queue  Only this queue's, or null.
     */
    #[\Override]
    public function count(mixed $connection = null, mixed $queue = null): int
    {
        return $this->store->count($connection, $queue);
    }

    /**
     * Remove failed jobs older than a moment.
     *
     * @param  \DateTimeInterface  $before  The moment.
     */
    #[\Override]
    public function prune(\DateTimeInterface $before): int
    {
        return $this->store->prune($before);
    }
}
