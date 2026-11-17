<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Http\Requests\ServiceWaitlists\JoinServiceWaitlistRequest;
use App\Http\Requests\ServiceWaitlists\ListServiceWaitlistEntriesRequest;
use App\Jobs\Services\OfferServiceUnits;
use App\Jobs\Services\SendServiceWaitlistNotice;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceWaitlistEntry;
use App\Services\Services\ServiceWaitlists;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the waitlists' tests: the holdings' base, with the waitlists' own form requests forgotten
 * after each call, a full service, an entry joined, the job run as the scheduler runs it, and the notices
 * the waitlists queued.
 */
abstract class ServiceWaitlistsTestCase extends ServiceHoldingsTestCase
{
    /** The form requests the waitlists' operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [JoinServiceWaitlistRequest::class, ListServiceWaitlistEntriesRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form request the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A service with numbered units, every one of them held by a holding brought for someone.
     *
     * @param  int  $units  How many units it has.
     */
    protected function fullService(int $units = 1): Service
    {
        $service = $this->services->service();
        for ($made = 0; $made < $units; $made++) {
            $this->holdings->brought($this->people->person(), $this->yearly($service), $this->services->unit($service));
        }

        return $service;
    }

    /**
     * A person joins a service's waitlist through the writer.
     *
     * @param  Service  $service  The service.
     * @param  Person  $person  Who joins.
     */
    protected function joined(Service $service, Person $person): ServiceWaitlistEntry
    {
        $entry = DB::transaction(fn (): object => $this->waitlists()->join($service, $person));
        $this->assertInstanceOf(ServiceWaitlistEntry::class, $entry);

        return $entry;
    }

    /**
     * An entry as it is stored now.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     */
    protected function fresh(ServiceWaitlistEntry $entry): ServiceWaitlistEntry
    {
        return $this->stored(ServiceWaitlistEntry::class)->whereKey($entry->id)->sole();
    }

    /**
     * The waitlists' writer.
     */
    protected function waitlists(): ServiceWaitlists
    {
        return $this->app->make(ServiceWaitlists::class);
    }

    /**
     * Run the job once, as the scheduler does.
     */
    protected function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:'.OfferServiceUnits::key()), fn (): mixed => $this->app->call([new OfferServiceUnits, 'handle']));
    }

    /**
     * The notices the waitlists queued about one entry, by key, in the order they were pushed.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     * @return list<string>
     */
    protected function noticesOf(ServiceWaitlistEntry $entry): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendServiceWaitlistNotice::class]]) : null;
            if ($sent instanceof SendServiceWaitlistNotice && $sent->entryId === $entry->public_id) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * How many hooks `service.waitlistOffered` the outbox holds about one entry.
     *
     * @param  ServiceWaitlistEntry  $entry  The entry.
     */
    protected function offeredHooks(ServiceWaitlistEntry $entry): int
    {
        return DB::table('hook_outbox')->where('name', 'service.waitlistOffered')->whereRaw("ids->>'serviceWaitlistEntryId' = ?", [$entry->public_id])->count();
    }
}
