<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Registrations\CancelRegistrationRequest;
use App\Http\Requests\Registrations\RegisterForSessionRequest;
use App\Http\Requests\Registrations\RegisterPersonForSessionRequest;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Documents\Document;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Programs\Programs;
use App\Services\Registrations\PricingLevelChanges;
use App\Services\Registrations\RegistrationPaidLines;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRepository;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\NewPerson;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramChange;
use App\Support\Refusal;
use App\Support\Sessions\CategoryDetails;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\SessionInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\QuotedRegistrations;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * The base of the registrations part's integration and operation tests, on the payments part's base.
 *
 * It gives each test the real ledger, charger and worker, the fake payment plugin and the price quote that prices at
 * face value, the sessions' ground and fixtures, an agreement every area the test makes lists, and the registrations'
 * own handler of a paid line and follow-up of a charge put back.
 */
abstract class RegistrationsTestCase extends PaymentsTestCase
{
    use QuotedRegistrations;

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, RegisterForSessionRequest::class, CancelRegistrationRequest::class, RegisterPersonForSessionRequest::class];

    protected SetUpForSessions $ground;

    protected SessionFixture $sessions;

    protected RegistrationFixture $registrations;

    protected InstalledPlugin $plugin;

    protected Document $placeAgreement;

    protected CategoryDetails $category;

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
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::SessionRegistration, function (Charge $charge): void {
            $this->app->make(Registrations::class)->undoFailed($charge);
        });
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::SessionPricingLevelChange, function (Charge $charge): void {
            $this->app->make(PricingLevelChanges::class)->chargeEnded($charge);
        });
        foreach ([Registrations::class, RegistrationFixture::class] as $holdsCharger) {
            $this->app->forgetInstance($holdsCharger);
        }
        $this->sessions = $this->app->make(SessionFixture::class);
        $this->registrations = $this->app->make(RegistrationFixture::class);
        $this->plugin = $this->fakePlugin();
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The first text.', [], null));
        $this->assertInstanceOf(Document::class, $made);
        $this->placeAgreement = $made;
        // Every area the test makes lists the agreement, so a session held there asks it (ACC-30, AGR-4).
        $this->ground = $this->app->make(SetUpForSessions::class)->listing($this->app->make(SignedAgreementFixture::class), $made);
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
    protected function membersClass(int $seats = 3, int $price = 2500, int $days = 10): Session
    {
        $program = $this->ground->membersProgram($this->money($price), $seats);

        return $this->sessions->membersClass($this->ground->area(), $this->category, $program, $this->at($days));
    }

    /**
     * A class for everyone with two prices and a materials fee.
     *
     * @param  int  $member  The member's price.
     * @param  int  $nonmember  The nonmember's price.
     * @param  int  $materials  The materials fee.
     */
    protected function twoPriceClass(int $member = 3000, int $nonmember = 4500, int $materials = 800): Session
    {
        $program = $this->ground->twoPriceProgram($this->money($member), $this->money($nonmember), $this->money($materials));

        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, $this->at(10));
    }

    /**
     * A session made through the part with age lines, for everyone, free, published.
     *
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  Its age lines.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     */
    protected function sessionWithAgeLines(array $lines, \DateTimeImmutable $start, bool $agreementsAsked = false): Session
    {
        return $this->programmedSession('Sample class for ages', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 10, ProgramAudience::Everyone, $agreementsAsked, $lines, $start);
    }

    /**
     * A published session, of a program of type event made for it through the programs part, made and
     * published through the sessions part, two hours long in the test's area.
     *
     * @param  string  $name  The program's name.
     * @param  list<PricingLevelInput>  $levels  The program's pricing levels.
     * @param  ?int  $seats  The program's seats; null for no limit or for its levels' numbers.
     * @param  ProgramAudience  $audience  Who can come.
     * @param  bool  $agreementsAsked  Whether it asks the agreements of its place.
     * @param  list<array{fromAge: int, line: AgeLine}>  $lines  Its age lines.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  int  $guestLimit  How many guests one registration of the session may bring.
     */
    protected function programmedSession(string $name, array $levels, ?int $seats, ProgramAudience $audience, bool $agreementsAsked, array $lines, \DateTimeImmutable $start, int $guestLimit = 0): Session
    {
        $programs = $this->app->make(Programs::class);
        $made = $programs->create(new NewProgram(
            name: $name,
            description: '',
            pricingLevels: $levels,
            lengthSeconds: null,
            seats: $seats,
            ageLines: $lines,
            type: ProgramType::EventProgram,
            audience: $audience,
            categoryIds: [$this->category->id],
            agreementsAsked: $agreementsAsked,
        ));
        $this->assertInstanceOf(Program::class, $made);
        $program = $programs->find($made->public_id);
        $this->assertNotNull($program);
        $book = $this->app->make(SessionRepository::class);
        $session = $book->create($program, $guestLimit === 0 ? new SessionInput([]) : new SessionInput(['guestLimit'], guestLimit: $guestLimit), null, SessionFixture::inAreas(), SessionFixture::timesIn($this->ground->area(), $start, $start->modify('+2 hours')));
        $this->assertInstanceOf(Session::class, $session);
        $published = $book->publish($session);
        $this->assertInstanceOf(Session::class, $published);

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
     * Set the seats of a session's program, as the programs part changes them, without running the job that
     * offers seats.
     *
     * @param  Session  $session  The session.
     * @param  int  $seats  Its program's new number of seats.
     */
    protected function programSeats(Session $session, int $seats): void
    {
        $this->assertInstanceOf(Program::class, $this->app->make(Programs::class)->change($this->programOf($session), new ProgramChange(null, null, null, false, null, true, $seats, null)));
    }

    /**
     * The program a session is of.
     *
     * @param  Session  $session  The session.
     */
    protected function programOf(Session $session): Program
    {
        return $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail();
    }

    /**
     * An amount in the organization's currency.
     *
     * @param  int  $amount  Minor units.
     */
    protected function money(int $amount): Money
    {
        return $this->sessions->money($amount);
    }

    /**
     * Close a session's registration at a moment, or within the hour after it: the whole hours before it
     * starts that put the close there.
     *
     * @param  Session  $session  The session.
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    protected function closeRegistrationAt(Session $session, \DateTimeImmutable $moment): void
    {
        $book = $this->app->make(SessionRepository::class);
        $start = $session->starts_at;
        $hours = intdiv($start->getTimestamp() - $moment->getTimestamp(), 3600);
        $this->assertInstanceOf(Session::class, $book->change($session, new SessionInput(['registrationClosesSecondsBefore'], registrationClosesSecondsBefore: $hours * 3600)));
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
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw("ids->>'registrationId' = ?", [$registrationId])->count();
    }
}
