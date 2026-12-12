<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Requests\NoShows\AppealNoShowRequest;
use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Jobs\NoShows\SendNoShowAppealNotice;
use App\Models\NoShows\NoShowAppeal;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\NoShows\NoShowAppealLinks;
use App\Services\NoShows\NoShowNotices;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of appeals of no-shows (docs/design.md EVT-22): the frontend's address set, so a
 * no-show's notice carries the link that appeals it; a person who missed one class; the calls of each
 * operation; the link's secret as the person's notice carried it, exchanged for its token; and the
 * notices of an appeal worked as the worker works them.
 */
abstract class NoShowAppealsTestCase extends RegistrationBlocksTestCase
{
    /** The frontend's address. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The words an appeal is made with. */
    protected const string REASON = 'My car broke down on the way, and I called ahead.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The body; none when null.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([AppealNoShowRequest::class, NoShowReasonRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person who missed one class that counts, its attendance submitted and its notice sent.
     *
     * @param  ?Person  $person  Who; a new member when null.
     * @return array{0: Person, 1: Registration}
     */
    protected function missedOne(?Person $person = null): array
    {
        $person ??= $this->member();
        $class = $this->aClass(3 + 7 * $this->stored(Registration::class)->where('person_id', $person->id)->count());
        $registration = $this->registered($class, $person);
        $this->submit($class);

        return [$person, $registration];
    }

    /**
     * Appeal a no-show.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; none when null.
     * @return TestResponse<Response>
     */
    protected function appeal(Registration $registration, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/noShowAppeals', ['reason' => self::REASON], $key === null ? $as : [...$as, 'Idempotency-Key' => $key]);
    }

    /**
     * Read an appeal.
     *
     * @param  NoShowAppeal|string  $appeal  The appeal, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    protected function readAppeal(NoShowAppeal|string $appeal, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/noShowAppeals/'.(is_string($appeal) ? $appeal : $appeal->public_id), headers: $as);
    }

    /**
     * Decline an appeal.
     *
     * @param  NoShowAppeal|string  $appeal  The appeal, or its id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; none when null.
     * @return TestResponse<Response>
     */
    protected function declineAppeal(NoShowAppeal|string $appeal, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/noShowAppeals/'.(is_string($appeal) ? $appeal : $appeal->public_id).'/decline', ['reason' => 'Nothing on record backs it.'], $key === null ? $as : [...$as, 'Idempotency-Key' => $key]);
    }

    /**
     * The appeal of a registration as stored now.
     *
     * @param  Registration  $registration  The registration.
     */
    protected function appealOf(Registration $registration): NoShowAppeal
    {
        return $this->stored(NoShowAppeal::class)->where('event_registration_id', $registration->id)->sole();
    }

    /**
     * The values of the notices of one key the notifier was handed for a cause, each as its recipient's row
     * key and every value it was filled with.
     *
     * @param  string  $key  The notice's key.
     * @param  string  $origin  Its cause.
     * @return list<array{0: ?int, 1: array<string, string>}>
     */
    protected function sentFor(string $key, string $origin): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['origin'] === $origin) {
                $found[] = [$sent['target']->recipient->person?->id, $sent['target']->values()];
            }
        }

        return $found;
    }

    /**
     * The secret of the link the person's notice of a no-show carried.
     *
     * @param  Registration  $registration  The no-show.
     */
    protected function secretFromNotice(Registration $registration): string
    {
        $sent = $this->sentFor(NoShowNotices::RECORDED, NoShowNotices::RECORDED.'.'.$registration->public_id);
        $this->assertNotSame([], $sent, 'The no-show was told.');
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.NoShowAppealLinks::PATH, '#').'\?secret=([A-Za-z0-9_%-]+)#', $sent[0][1]['link'] ?? '', $found), 'The person\'s notice carries the link.');

        return rawurldecode($found[1] ?? '');
    }

    /**
     * A new link's secret for a no-show, issued as the worker issues one.
     *
     * @param  Registration  $registration  The no-show.
     */
    protected function issued(Registration $registration): string
    {
        $secret = $this->actors->actingAs(FakeActorContext::job('queuedJob:noShows'), fn (): mixed => $this->app->make(SinglePurposeLinkRepository::class)->issue(SinglePurposeLinkType::NoShowAppeal, $registration->public_id));
        $this->assertIsString($secret);

        return $secret;
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * Work the notices of appeals the test pushed, as the worker would, and take them off the queue.
     *
     * @return int How many were worked.
     */
    protected function workAppealNotices(): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendNoShowAppealNotice%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendNoShowAppealNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendNoShowAppealNotice) {
                continue;
            }
            $this->actors->actingAs(FakeActorContext::job('queuedJob:noShows'), fn (): mixed => $this->app->call([$job, 'handle']));
            $worked++;
        }

        return $worked;
    }
}
