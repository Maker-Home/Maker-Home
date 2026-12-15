<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Calendar\ListSessionsRequest;
use App\Http\Requests\TeachingOffers\AcceptTeachingOfferRequest;
use App\Http\Requests\TeachingOffers\DeclineTeachingOfferRequest;
use App\Http\Requests\TeachingOffers\ListTeachingOffersRequest;
use App\Http\Requests\TeachingOffers\OfferToTeachRequest;
use App\Http\Requests\TeachingOffers\WithdrawTeachingOfferRequest;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Certifications\CertificationHoldings;
use App\Support\ActedBy;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Demand\DemandTestCase;

/**
 * What the tests of offers to teach share (docs/design.md EVT-18): a program over the threshold with no
 * class coming, a class coming with no instructor, a person on a program's list of instructors with a
 * second factor live, offering through the operation, an admin who runs events, and a hook as the
 * notifications part is given it.
 */
abstract class TeachingOffersTestCase extends DemandTestCase
{
    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [OfferToTeachRequest::class, ListTeachingOffersRequest::class, AcceptTeachingOfferRequest::class, DeclineTeachingOfferRequest::class, WithdrawTeachingOfferRequest::class, ListSessionsRequest::class];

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
     * A program that needs a teacher: three people asked for it, and no session of it is coming.
     */
    protected function neededProgram(): Program
    {
        $program = $this->demandProgram();
        for ($asked = 0; $asked < 3; $asked++) {
            $this->asked($program);
        }

        return $program;
    }

    /**
     * Offer through the operation, with an idempotency key of its own unless one is given.
     *
     * @param  Person  $person  Whose path it is.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?string  $key  The idempotency key; null for a new one.
     * @return TestResponse<Response>
     */
    protected function offer(Person $person, array $body, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/teachingOffers', $body, [...$as, 'Idempotency-Key' => $key ?? 'offer-'.$this->unknownId()->value]);
    }

    /**
     * Accept through the operation, with an idempotency key of its own unless one is given.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?string  $key  The idempotency key; null for a new one.
     * @return TestResponse<Response>
     */
    protected function accept(string $offerId, array $body, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/teachingOffers/'.$offerId.'/accept', $body, [...$as, 'Idempotency-Key' => $key ?? 'accept-'.$this->unknownId()->value]);
    }

    /**
     * Decline through the operation, with an idempotency key of its own.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    protected function decline(string $offerId, array $body, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/teachingOffers/'.$offerId.'/decline', $body, [...$as, 'Idempotency-Key' => 'decline-'.$this->unknownId()->value]);
    }

    /**
     * Withdraw through the operation.
     *
     * @param  string  $offerId  The offer's public id.
     * @param  array<string, string>  $as  Who calls.
     * @return TestResponse<Response>
     */
    protected function withdraw(string $offerId, array $as): TestResponse
    {
        return $this->callOperationFromRead('DELETE', '/api/v1/teachingOffers/'.$offerId, headers: $as);
    }

    /**
     * Two starts some days on, as an offer sends them.
     *
     * @return list<string>
     */
    protected function starts(): array
    {
        $evening = CarbonImmutable::now()->addDays(14)->setTime(18, 0)->utc();

        return [$evening->format('Y-m-d\TH:i:s\Z'), $evening->addDays(7)->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * An admin who runs sessions, reads, accepts and declines every offer, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function sessionsAdmin(): array
    {
        return $this->signedIn([Permission::EventsTeachingOfferView, Permission::EventsTeachingOfferAccept, Permission::EventsTeachingOfferDecline, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsProgramView, Permission::EventsDemandView]);
    }

    /**
     * An offer as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    protected function offerRecord(string $id): TeachingOffer
    {
        $offer = $this->stored(TeachingOffer::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(TeachingOffer::class, $offer);

        return $offer;
    }

    /**
     * The hooks of a name in the outbox whose ids hold a value, each as its ids and facts together.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $field  The id's name.
     * @param  string  $value  Its value.
     * @return list<array<string, mixed>> What each was about.
     */
    protected function hooksWith(HookName $name, string $field, string $value): array
    {
        $found = [];
        foreach (DB::table('hook_outbox')->where('name', $name->value)->whereRaw('ids->>? = ?', [$field, $value])->orderBy('id')->get() as $row) {
            $found[] = [...(array) json_decode((string) $row->ids, true, 8, JSON_THROW_ON_ERROR), ...(array) json_decode((string) $row->details, true, 8, JSON_THROW_ON_ERROR)];
        }

        return $found;
    }

    /**
     * A hook as the notifications part is given it.
     *
     * @param  HookName  $name  The hook.
     * @param  array<string, string>  $ids  What it is about.
     */
    protected function hook(HookName $name, array $ids): HookAnnouncement
    {
        return new HookAnnouncement($this->unknownId(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $ids, [], [], null, null, null);
    }

    /**
     * A notice of the catalogue by its key.
     *
     * @param  string  $key  Its key.
     */
    protected function notice(string $key): NotificationEntry
    {
        $entry = $this->app->make(NotificationCatalogue::class)->find($key);
        $this->assertInstanceOf(NotificationEntry::class, $entry);

        return $entry;
    }

    /**
     * A session as stored now, by its public id.
     *
     * @param  string  $id  Its public id.
     */
    protected function sessionOf(string $id): Session
    {
        $session = $this->stored(Session::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(Session::class, $session);

        return $session;
    }

    /**
     * End a person's holding of a program's certification for its teachers, which takes them off its list.
     *
     * @param  int  $programKey  The program's row key.
     * @param  int  $personKey  The person's row key.
     */
    protected function revokeInstructor(int $programKey, int $personKey): void
    {
        $certification = $this->stored(Program::class)->whereKey($programKey)->value('instructor_certification_id');
        $holding = $this->stored(CertificationHolding::class)->where('certification_id', $certification)->where('person_id', $personKey)->whereNull('revoked_at')->sole();
        $this->assertInstanceOf(CertificationHolding::class, $holding);
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::system(), 'Unsafe at the machine.');
    }
}
