<?php

declare(strict_types=1);

namespace Tests\Feature\Claims;

use App\Contracts\Notifications\Notifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Claims\StartClaimInvitationRunRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Permissions\PermissionFunction;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Api\HidingPermissionAnswer;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The base of the claims part's tests, on the memberships part's base: real callers, the real permission
 * function, every setting at its default as values a test can change. Notices are recorded and not sent,
 * and the jobs go on a queue of the test's own, which the test drives with a worker. A person the move
 * brought is linked from an import source of the test's own that is in use.
 */
abstract class ClaimsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, StartClaimInvitationRunRequest::class];

    protected RecordingNotifier $notifier;

    protected SignInPagesQueue $queue;

    /** The import source of the test's own, made the first time a person is brought. */
    private ?PluginRecord $source = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $this->notifier);
        $this->queue = new SignInPagesQueue('claims'.Str::random(12));
        $this->app->instance(SignInPagesQueue::class, $this->queue);
    }

    /**
     * Call an operation, as the base class does, forgetting the claims' form requests after it.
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
     * Link a person from the test's import source, as the move brings them.
     *
     * @param  ?Person  $person  The person; a new one with an address on file when null.
     */
    protected function brought(?Person $person = null): Person
    {
        $person ??= $this->people->person();
        DB::transaction(function () use ($person): void {
            if ($this->source === null) {
                $this->source = new PluginRecord(['name' => 'Source'.Str::random(8), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
                $this->source->save();
            }
            (new ImportLink(['plugin_id' => $this->source->id, 'kind' => ImportLinkKind::Person, 'source_reference' => 'p-'.Str::random(10), 'person_id' => $person->id]))->save();
        });

        return $person;
    }

    /**
     * Leave the people this test brought as the only ones the move brought: every other source's link
     * to a person is undone, so a run of invitations meets this test's people alone.
     */
    protected function onlyThisTestBrought(): void
    {
        DB::transaction(function (): void {
            $others = (new ImportLink)->newQuery()->where('kind', ImportLinkKind::Person->value)->whereNull('ended_at');
            if ($this->source !== null) {
                $others->where('plugin_id', '!=', $this->source->id);
            }
            foreach ($others->orderBy('id')->get() as $link) {
                $link->fill(['ended_at' => now(), 'end_kind' => ImportLinkEnd::Undone]);
                $link->save();
            }
        });
    }

    /**
     * The real permission function with some people's fields hidden, bound for the rest of the test.
     */
    protected function hiding(): HidingPermissionAnswer
    {
        $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
        $this->app->instance(PermissionAnswer::class, $hiding);

        return $hiding;
    }

    /**
     * Let a worker take every job on the test's queue.
     *
     * @return int How many it took.
     */
    protected function workQueue(): int
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue->name)->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue->name, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(200, $taken, 'The queue drains.');
        }
        $this->actors->actAs(FakeActorContext::person());

        return $taken;
    }

    /**
     * The jobs waiting on the test's queue.
     */
    protected function waitingJobs(): int
    {
        return DB::table('jobs')->where('queue', $this->queue->name)->count();
    }

    /**
     * An idempotency key header beside other headers.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, string>
     */
    protected function keyed(array $headers): array
    {
        return [...$headers, 'Idempotency-Key' => $this->ids->next()->value];
    }
}
