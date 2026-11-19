<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\HookName;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Registrations\CreateSignatureRequestRequest;
use App\Http\Requests\Registrations\ReadSignatureRequestRequest;
use App\Http\Requests\Registrations\SignSignatureRequestAgreementRequest;
use App\Jobs\Registrations\SendSignatureRequestLink;
use App\Listeners\Registrations\CheckInOnceWaiverSigned;
use App\Models\Agreements\Agreement;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Agreements\AgreementBook;
use App\Services\Registrations\SignatureRequestLinks;
use App\Support\Agreements\NewAgreement;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationTarget;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationSettings;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * The base of the tests of signature requests (docs/design.md AGR-6): a class that asks the waiver, its
 * instructor, and a person registered for it who arrived waiting on a waiver they have not signed; and the
 * press, the list, the read and the signing through the API, and the worker that sends an emailed link.
 */
abstract class SignatureRequestsTestCase extends AttendanceTestCase
{
    /** The frontend's address, which a link opens a page of. */
    protected const string FRONTEND = 'https://members.example.org';

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateSignatureRequestRequest::class, ReadSignatureRequestRequest::class, SignSignatureRequestAgreementRequest::class, PagedListRequest::class];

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
     * A class that asks the waiver, a person who teaches it, and a person registered for it who arrived at
     * its meeting waiting on a newer waiver they have not signed, the clock at the meeting's start.
     *
     * @param  ?Person  $person  Who arrives; a new member when null.
     * @param  list<Person>  $others  More people registered for the class, who do not arrive.
     * @return array{event: Event, teacher: Person, person: Person, registration: Registration, meeting: EventMeeting, checkInId: string, as: array<string, string>}
     */
    protected function arrivedWaiting(?Person $person = null, array $others = []): array
    {
        $event = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person ??= $this->member(null);
        $registration = $this->registered($event, $person);
        foreach ($others as $other) {
            $this->registered($event, $other);
        }
        $this->newWaiver();
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $arrived = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);

        return ['event' => $event, 'teacher' => $teacher, 'person' => $person, 'registration' => $registration, 'meeting' => $meeting, 'checkInId' => (string) $arrived->json('id'), 'as' => $as];
    }

    /**
     * Name a new waiver in the setting, which nobody has signed yet.
     */
    protected function newWaiver(): void
    {
        $made = DB::transaction(fn (): Agreement|Refusal => $this->app->make(AgreementBook::class)->create(new NewAgreement('waiver'.bin2hex(random_bytes(5)), 'Liability waiver', 'The new text.', false, null)));
        $this->assertInstanceOf(Agreement::class, $made);
        $this->waiver = $made;
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $made->key);
    }

    /**
     * Press Show code to sign for a check-in.
     *
     * @param  string  $checkInId  The check-in's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function press(string $checkInId, array $as, ?string $key = null, array $body = ['delivery' => 'code']): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/eventCheckIns/'.$checkInId.'/signatureRequests', $body, [...$as, 'Idempotency-Key' => $key ?? 'sign-code-'.$this->unknownId()->value]);
    }

    /**
     * Read a request with a secret, as anyone, or with none as a caller.
     *
     * @param  string  $id  The request's id.
     * @param  ?string  $secret  The secret sent; null for none.
     * @param  array<string, string>  $as  The caller's headers; none for anyone.
     * @return TestResponse<Response>
     */
    protected function read(string $id, ?string $secret, array $as = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/signatureRequests/'.$id.($secret === null ? '' : '?secret='.urlencode($secret)), headers: $as);
    }

    /**
     * Sign the waiver through a request, as anyone, with its current version.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     * @param  array<string, mixed>  $more  More of the body, or fields in place of the usual ones.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function sign(TestResponse $made, array $more = [], ?string $key = null): TestResponse
    {
        $version = $this->app->make(AgreementBook::class)->currentVersions([$this->waiver])[$this->waiver->id];
        $body = ['secret' => (string) $made->json('secret'), 'agreementKey' => $this->waiver->key, 'versionNumber' => $version->number, 'nameAsSigned' => 'Sample Signer', ...$more];

        return $this->callOperation('POST', '/api/v1/signatureRequests/'.$made->json('id').'/agreementSignatures', $body, ['Idempotency-Key' => $key ?? 'sign-'.$this->unknownId()->value]);
    }

    /**
     * Where a request stands, read with its secret.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     */
    protected function statusOf(TestResponse $made): string
    {
        return (string) $this->read((string) $made->json('id'), (string) $made->json('secret'))->assertStatus(200)->json('status');
    }

    /**
     * Deliver the hooks of a person's signatures to the listener that checks them in, as the queue does.
     *
     * @param  Person  $person  The person who signed.
     */
    protected function deliverSignatureHooks(Person $person): void
    {
        $count = DB::table('hook_outbox')->where('name', HookName::AgreementSigned->value)->whereRaw("ids->>'personId' = ?", [$person->public_id])->count();
        $this->assertGreaterThan(0, $count, 'The signature is announced.');
        $this->app->make(CheckInOnceWaiverSigned::class)->handle(new HookAnnouncement(PublicId::fromBits(random_bytes(16)), HookName::AgreementSigned, 1, new \DateTimeImmutable, ['personId' => $person->public_id], [], [], null, null, null));
    }

    /**
     * Press Email the link for a check-in.
     *
     * @param  string  $checkInId  The check-in's id.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $typed  An address typed in place of the one on record; null for none.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function email(string $checkInId, array $as, ?string $typed = null, ?string $key = null): TestResponse
    {
        return $this->press($checkInId, $as, $key, ['delivery' => 'email', ...($typed === null ? [] : ['email' => $typed])]);
    }

    /**
     * Run each job pushed that sends a request's link, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendLinks(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendSignatureRequestLink%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSignatureRequestLink::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendSignatureRequestLink) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSignatureRequestLink'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * The secret of the link a mail of a request carried.
     *
     * @param  NotificationTarget  $mail  The mail, as the notifier was handed it.
     */
    protected function secretOf(NotificationTarget $mail): string
    {
        $this->assertSame(1, preg_match('#'.preg_quote(self::FRONTEND.SignatureRequestLinks::PATH, '#').'\?secret=([A-Za-z0-9_%-]+)#', implode(' ', $mail->values()), $found), 'The mail carries the link.');

        return rawurldecode($found[1] ?? '');
    }

    /**
     * The headers of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    protected function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * The address a person's messages go to.
     *
     * @param  Person  $person  The person.
     */
    protected function addressOf(Person $person): string
    {
        $address = $this->app->make(PersonRecords::class)->email($person)?->value;
        $this->assertNotNull($address, 'The person has an address on record.');

        return $address;
    }

    /**
     * A check-in as it now stands.
     *
     * @param  string  $checkInId  Its id.
     */
    protected function checkInNow(string $checkInId): EventCheckIn
    {
        return $this->stored(EventCheckIn::class)->where('public_id', $checkInId)->sole();
    }
}
