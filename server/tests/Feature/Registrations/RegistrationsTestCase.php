<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Registrations\CancelRegistrationRequest;
use App\Http\Requests\Registrations\RegisterForEventRequest;
use App\Http\Requests\Registrations\RegisterPersonForEventRequest;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Events\EventRepository;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Registrations\PricingLevelChanges;
use App\Services\Registrations\RegistrationPaidLines;
use App\Services\Registrations\Registrations;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Events\EventCategoryDetails;
use App\Support\Events\EventInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Events\SetUpForEvents;
use Tests\Support\Registrations\QuotedRegistrations;

/**
 * The base of the registrations part's integration and operation tests: the payments part's base, with its
 * real ledger, charger and worker, the fake payment plugin and the price quote that prices at face value;
 * with the events' ground and fixtures, an agreement every area the test makes lists, and the registrations' own
 * handler of a paid line and follow-up of a charge put back.
 */
abstract class RegistrationsTestCase extends PaymentsTestCase
{
    use QuotedRegistrations;

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, RegisterForEventRequest::class, CancelRegistrationRequest::class, RegisterPersonForEventRequest::class];

    protected SetUpForEvents $ground;

    protected EventFixture $events;

    protected RegistrationFixture $registrations;

    protected InstalledPlugin $plugin;

    protected Document $placeAgreement;

    protected EventCategoryDetails $category;

    /** The day the test started, at its start in UTC. */
    protected CarbonImmutable $today;

    /**
     * Back to the moment the test started at, noon UTC of its day, and never to the machine's own time. A
     * test that returned to the real time would pass or fail by the hour it is run at: a sign-in made at
     * the test's noon is idle past its limit once the real day has gone an hour beyond it.
     */
    #[\Override]
    public function travelBack(): \DateTimeInterface
    {
        $this->travelTo($this->today->setTime(12, 0));

        return CarbonImmutable::now();
    }

    #[\Override]
    protected function setUp(): void
    {
        // The clock stands at noon UTC of the day the test starts, before anything is made, so that a run
        // that crosses midnight makes its days from one day alone.
        $this->today = CarbonImmutable::now()->utc()->startOfDay();
        $this->travelTo($this->today->setTime(12, 0));
        parent::setUp();
        // The ledger's and the payments part's bases set every part's handler of a paid line and follow-up
        // of a charge aside; this one puts the registrations' back, the ones under test.
        foreach ([InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RegistrationPaidLines::class));
        }
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::EventRegistration, function (Charge $charge): void {
            $this->app->make(Registrations::class)->undoFailed($charge);
        });
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::EventPricingLevelChange, function (Charge $charge): void {
            $this->app->make(PricingLevelChanges::class)->chargeEnded($charge);
        });
        foreach ([Registrations::class, RegistrationFixture::class] as $holdsCharger) {
            $this->app->forgetInstance($holdsCharger);
        }
        $this->events = $this->app->make(EventFixture::class);
        $this->registrations = $this->app->make(RegistrationFixture::class);
        $this->plugin = $this->fakePlugin();
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The first text.', false, null));
        $this->assertInstanceOf(Document::class, $made);
        $this->placeAgreement = $made;
        // Every area the test makes lists the agreement, so an event held there asks it (ACC-30, AGR-4).
        $this->ground = $this->app->make(SetUpForEvents::class)->listing($this->app->make(SignedAgreementFixture::class), $made);
        $this->category = $this->ground->category();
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
     * A member in good standing with a saved method whose charges end as a word chooses, and who has
     * signed the agreement.
     *
     * @param  ?string  $word  How their charges end; null for no saved method.
     */
    protected function member(?string $word = 'succeeded'): Person
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);
        if ($word !== null) {
            $this->savedFake($person, $this->plugin, $word);
        }
        $this->signAgreement($person);

        return $person;
    }

    /**
     * Record the current agreement signed by a person, or by their guardian for them.
     *
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null for the person.
     */
    protected function signAgreement(Person $person, ?Person $guardian = null): void
    {
        $book = $this->app->make(TestAgreements::class);
        $version = $book->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $signed = DB::transaction(fn (): object => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Portal, $guardian)));
        $this->assertNotInstanceOf(Refusal::class, $signed);
    }

    /**
     * A class for members with some seats and a member's price, starting some days from now.
     *
     * @param  int  $seats  Its seats.
     * @param  int  $price  The member's price, in minor units.
     * @param  int  $days  How many days from now it starts.
     */
    protected function membersClass(int $seats = 3, int $price = 2500, int $days = 10): Event
    {
        $course = $this->ground->membersCourse($this->money($price), $seats);

        return $this->events->membersClass($this->ground->area(), $this->category, $course, $this->at($days));
    }

    /**
     * A class for everyone with two prices and a materials fee.
     *
     * @param  int  $member  The member's price.
     * @param  int  $nonmember  The nonmember's price.
     * @param  int  $materials  The materials fee.
     */
    protected function twoPriceClass(int $member = 3000, int $nonmember = 4500, int $materials = 800): Event
    {
        $course = $this->ground->twoPriceCourse($this->money($member), $this->money($nonmember), $this->money($materials));

        return $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at(10));
    }

    /**
     * An event made through the part with age lines, for everyone, free, published.
     *
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  Its age lines.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     */
    protected function eventWithAgeLines(array $lines, \DateTimeImmutable $start, bool $agreementsAsked = false): Event
    {
        $book = $this->app->make(EventRepository::class);
        $input = new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked'],
            title: 'Sample class for ages',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: 10,
            agreementsAsked: $agreementsAsked,
            ageLines: $lines,
        );
        $event = $book->create($input, null, EventFixture::inAreas(), [EventFixture::meetingIn($this->ground->area(), null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * A person with no sign-in, born on a day.
     *
     * @param  \DateTimeImmutable  $born  The day of birth.
     */
    protected function bornOn(\DateTimeImmutable $born): Person
    {
        $tail = bin2hex(random_bytes(4));

        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Sample Person {$tail}", dateOfBirth: $born, email: "person-{$tail}@example.org"));
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    protected function money(int $amount): Money
    {
        return $this->events->money($amount);
    }

    /**
     * Close an event's registration at a moment, or within the hour after it: the whole hours before its
     * first meeting starts that put the close there.
     *
     * @param  Event  $event  The event, with a meeting.
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    protected function closeRegistrationAt(Event $event, \DateTimeImmutable $moment): void
    {
        $book = $this->app->make(EventRepository::class);
        $start = $book->meetingsOf([$event])[$event->id][0]->starts_at;
        $hours = intdiv($start->getTimestamp() - $moment->getTimestamp(), 3600);
        $this->assertInstanceOf(Event::class, $book->change($event, new EventInput(['registrationClosesHoursBefore'], registrationClosesHoursBefore: $hours)));
    }

    /**
     * A moment some whole days from the clock's day, at an hour of the day in UTC. The clock stands still
     * from setUp on, so the day moves only where the test travels.
     *
     * @param  int  $days  How many days on.
     * @param  int  $hour  The hour, in UTC.
     */
    protected function at(int $days, int $hour = 16): \DateTimeImmutable
    {
        return CarbonImmutable::now()->utc()->startOfDay()->addDays($days)->setTime($hour, 0)->toDateTimeImmutable();
    }

    /**
     * The notices pushed about a registration, by their keys, in order.
     *
     * @param  string  $registrationId  The registration's public id.
     * @return list<string>
     */
    protected function noticesFor(string $registrationId): array
    {
        $keys = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$registrationId.'%')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendRegistrationNotice::class]]) : null;
            if ($sent instanceof SendRegistrationNotice && $sent->registrationId === $registrationId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * How many hooks of one name the outbox holds about one registration.
     *
     * @param  string  $hook  The hook's name.
     * @param  string  $registrationId  The registration's public id.
     */
    protected function hooksOf(string $hook, string $registrationId): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw("ids->>'eventRegistrationId' = ?", [$registrationId])->count();
    }
}
