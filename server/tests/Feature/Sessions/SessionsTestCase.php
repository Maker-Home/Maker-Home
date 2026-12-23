<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookArea;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Http\Requests\Calendar\ListAreaBusyTimesRequest;
use App\Http\Requests\Calendar\ListSessionsRequest;
use App\Http\Requests\Sessions\CancelSessionRequest;
use App\Http\Requests\Sessions\ChangeSessionRequest;
use App\Http\Requests\Sessions\CreateSessionRequest;
use App\Http\Requests\Sessions\ReadSessionNeighborsRequest;
use App\Http\Requests\Sessions\RepeatSessionRequest;
use App\Http\Requests\Sessions\SetSessionInstructorsRequest;
use App\Http\Requests\Sessions\SetSessionLinksRequest;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Support\Memberships\Money;
use App\Support\Programs\NewProgram;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * The base of the events part's integration and operation tests, on the memberships part's base.
 *
 * It gives each test a person acting, hooks recorded, every setting at its default as values a test can change, real
 * callers and the real permission function over real roles, standing and sets of people. The areas, categories and
 * programs a session names are made through {@see SetUpForSessions} alone.
 */
abstract class SessionsTestCase extends MembershipsTestCase
{
    /** The form requests an operation of the two tags binds, forgotten after each call. */
    private const array FORM_REQUESTS = [CreateSessionRequest::class, ChangeSessionRequest::class, SetSessionInstructorsRequest::class, SetSessionLinksRequest::class, CancelSessionRequest::class, RepeatSessionRequest::class, ListSessionsRequest::class, ListAreaBusyTimesRequest::class, ReadSessionNeighborsRequest::class];

    protected SetUpForSessions $ground;

    protected SessionFixture $sessions;

    /** The day the test started, at its start in UTC. */
    protected CarbonImmutable $today;

    #[\Override]
    protected function setUp(): void
    {
        // The clock stands at noon UTC of the day the test starts, before anything is made, so that a run
        // that crosses midnight makes its days from one day alone.
        $this->today = CarbonImmutable::now()->utc()->startOfDay();
        $this->travelTo($this->today->setTime(12, 0));
        parent::setUp();
        $this->ground = $this->app->make(SetUpForSessions::class);
        $this->sessions = $this->app->make(SessionFixture::class);
    }

    /**
     * Call an operation, as the base class does, forgetting the two tags' form requests after it.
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
     * An admin who runs sessions, holding every permission of Events, and the header that names them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function admin(): array
    {
        return $this->signedIn(self::everyPermissionOf([Area::Events]));
    }

    /**
     * Put some people on the list of instructors of a class's program, as the programs part adds them,
     * so they may be named on its classes (CERT-11).
     *
     * @param  Session  $session  The session; one of a session, which names its hosts from the whole roll, is left as it is.
     * @param  list<Person>  $people  Who is added.
     */
    protected function onProgramList(Session $session, array $people): void
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail();
        if (! $program->isClass()) {
            return;
        }
        foreach ($people as $person) {
            $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
        }
    }

    /**
     * A person signed in with a membership of a standing, and the header that names them.
     *
     * @param  \Closure(): Membership  $membership  Makes the membership, held by the person.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function memberSignedIn(\Closure $membership): array
    {
        $made = $membership();
        $holder = $this->stored(Person::class)->whereKey($made->person_id)->firstOrFail();

        return $this->signedIn(person: $holder);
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
     * A moment some whole days from the clock's day, at an hour of the day in UTC. The clock stands still
     * from setUp on, so the day moves only where the test travels.
     *
     * @param  int  $days  How many days on.
     * @param  int  $hour  The hour, in UTC.
     */
    protected function at(int $days, int $hour = 18): \DateTimeImmutable
    {
        return CarbonImmutable::now()->utc()->startOfDay()->addDays($days)->setTime($hour, 0)->toDateTimeImmutable();
    }

    /**
     * The start and the end a new session is made with in a body: some whole days on, from six in the evening to
     * eight, in UTC.
     *
     * @param  int  $days  How many days on.
     * @return array{startsAt: string, endsAt: string}
     */
    protected function timesBody(int $days = 3): array
    {
        return ['startsAt' => self::iso($this->at($days)), 'endsAt' => self::iso($this->at($days, 20))];
    }

    /**
     * A moment as the API takes it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    protected static function iso(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The ids of the sessions a call of the calendar answers, every page followed.
     *
     * @param  string  $query  The query, without a cursor.
     * @param  array<string, string>  $headers  Headers to send.
     * @return list<string>
     */
    protected function listed(string $query, array $headers = []): array
    {
        return array_map(static fn (array $item): string => (string) $item['id'], $this->calendarItems($query, $headers));
    }

    /**
     * The whole items a call of the calendar answers, every page followed, so that a test finds its own
     * session however many other tests' sessions share the span.
     *
     * @param  string  $query  The query, without a cursor.
     * @param  array<string, string>  $headers  Headers to send.
     * @return list<array<string, mixed>>
     */
    protected function calendarItems(string $query, array $headers = []): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/sessions?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $items[] = (array) $item;
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * The calendar's query for a span of days around now and one category.
     *
     * @param  string  $categoryId  The category.
     * @param  int  $fromDays  The first day, in days from today.
     * @param  int  $untilDays  The last day, in days from today.
     */
    protected function span(string $categoryId, int $fromDays = -1, int $untilDays = 60): string
    {
        $today = CarbonImmutable::now()->utc();

        return 'from='.$today->addDays($fromDays)->format('Y-m-d').'&until='.$today->addDays($untilDays)->format('Y-m-d').'&categoryId='.$categoryId;
    }

    /**
     * The hooks of the Events area announced so far, each with what it is about and the fields it says
     * changed.
     *
     * @return list<array{HookName, array<string, string|int|bool|null>, list<string>}>
     */
    protected function sessionHooks(): array
    {
        return array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0]->area() === HookArea::Events));
    }

    /**
     * A place elsewhere, which holds no area.
     */
    protected static function elsewhere(): SessionPlaceInput
    {
        return new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'The parking lot');
    }

    /**
     * The path that makes a session of a program of type event made for the test, named and in the
     * categories given, with the program's facts given.
     *
     * @param  string  $name  The program's name.
     * @param  list<string>  $categoryIds  Its categories.
     * @param  array{description?: string, seats?: ?int, audience?: ProgramAudience, agreementsAsked?: bool, pricingLevels?: list<PricingLevelInput>, registration?: SessionRegistration}  $facts  Its other facts.
     */
    protected function sessionsOf(string $name, array $categoryIds = [], array $facts = []): string
    {
        return '/api/v1/programs/'.$this->eventProgram($name, $categoryIds, $facts)->id.'/sessions';
    }

    /**
     * A program of type event made for the test through the programs part, as the sessions part reads it,
     * named and in the categories given, with the facts given.
     *
     * @param  string  $name  The program's name.
     * @param  list<string>  $categoryIds  Its categories.
     * @param  array{description?: string, seats?: ?int, audience?: ProgramAudience, agreementsAsked?: bool, pricingLevels?: list<PricingLevelInput>, registration?: SessionRegistration}  $facts  Its other facts.
     *
     * @throws \LogicException When the programs part refuses it.
     */
    protected function eventProgram(string $name, array $categoryIds = [], array $facts = []): ProgramDetails
    {
        $programs = $this->app->make(Programs::class);
        $made = $programs->create(new NewProgram(
            name: $name,
            description: $facts['description'] ?? '',
            pricingLevels: $facts['pricingLevels'] ?? [PricingLevelInput::blank()],
            lengthSeconds: null,
            seats: $facts['seats'] ?? null,
            ageLines: [],
            type: ProgramType::EventProgram,
            audience: $facts['audience'] ?? ProgramAudience::Everyone,
            categoryIds: $categoryIds,
            agreementsAsked: $facts['agreementsAsked'] ?? true,
            registration: $facts['registration'] ?? SessionRegistration::Here,
        ));
        if ($made instanceof Refusal) {
            throw new \LogicException("The program was refused: {$made->devMessage}");
        }

        return $programs->find($made->public_id) ?? throw new \LogicException('The program made is not found.');
    }

    /**
     * The id of a session's program.
     *
     * @param  Session  $session  The session.
     */
    protected function programIdOf(Session $session): string
    {
        return $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail()->public_id;
    }

    /**
     * The stored record of a session, read again.
     *
     * @param  Session  $session  The session.
     */
    protected function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->firstOrFail();
    }
}
