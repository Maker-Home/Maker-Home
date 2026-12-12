<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Certifications\RenewalMethod;
use App\Http\Requests\Registrations\ReadEventWalkInCodeRequest;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Events\EventInstructors;
use App\Services\Ledger\LedgerReader;
use App\Support\Certifications\CertificationDetails;
use App\Support\System\SystemSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Registrations\QuotedRegistrations;

/**
 * The base of the tests of registering with an event walk-in code (docs/design.md EVT-40, W-127): an
 * instructor's press through the API, and the person's two ways of registering with the code it made, a
 * member's saved method and a purchase paid at the checkout, signed in or not, beside the classes each
 * lifted check needs.
 */
abstract class EventWalkInsTestCase extends WaitlistTestCase
{
    /** The words of every refusal of a code. */
    protected const string REFUSED = 'This code no longer works. Ask the instructor for a new one.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
    }

    /**
     * Call an operation, as the base class does, forgetting the read's form request too.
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
        $this->app->forgetInstance(ReadEventWalkInCodeRequest::class);

        return $response;
    }

    /**
     * Make people teach an event, each put on its course's list of instructors first.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who teaches it.
     */
    protected function teach(Event $event, array $people): void
    {
        $course = $event->course_id === null ? null : $this->stored(Course::class)->whereKey($event->course_id)->firstOrFail();
        if ($course instanceof Course) {
            foreach ($people as $person) {
                $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $course, $person));
            }
        }
        $this->assertTrue($this->app->make(EventInstructors::class)->set($event, $people));
    }

    /**
     * An instructor of an event presses Add a walk-in: they are made one of its instructors where none is given.
     *
     * @param  Event  $event  The event.
     * @param  ?Person  $teacher  Who presses, who teaches it already; a new instructor when null.
     * @return array{id: string, secret: string} The code's id and secret.
     */
    protected function code(Event $event, ?Person $teacher = null): array
    {
        if ($teacher === null) {
            $teacher = $this->people->withSignIn();
            $this->teach($event, [$teacher]);
        }
        $made = $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/walkInCodes', null, [...$this->signedIn(person: $teacher)[1], 'Idempotency-Key' => 'walk-in-'.$this->unknownId()->value]);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['id' => (string) $made->json('id'), 'secret' => (string) $made->json('secret')];
    }

    /**
     * Register a person with their saved method through the operation, with a code or without. With a
     * code, the amount sent as shown is what the code's read gives the person now, and without one what
     * the price quote gives for everyone it registers ({@see QuotedRegistrations}), unless the body names
     * one.
     *
     * @param  Person  $person  Who registers themselves.
     * @param  Event  $event  The event.
     * @param  ?array{id: string, secret: string}  $code  The code; null for none.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function registerWith(Person $person, Event $event, ?array $code, array $more = []): TestResponse
    {
        $shown = $code === null || array_key_exists('expectedTotal', $more) ? null : $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $person)[1])->json('amountDue');
        $quoted = $code !== null || array_key_exists('expectedTotal', $more) ? [] : $this->shownTotal($event, $person, $more['attendeeIds'] ?? [], $more['code'] ?? null, $more['donation'] ?? null, $more['pricingLevelIds'] ?? []);
        $body = ['eventId' => $event->public_id, ...($code === null ? [] : ['walkInCode' => $code]), ...($code === null || array_key_exists('expectedTotal', $more) ? [] : ['expectedTotal' => is_array($shown) ? $shown : ['amount' => 0, 'currency' => self::CURRENCY]]), ...$quoted, ...$more];

        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/eventRegistrations', $body, [...$this->signedIn(person: $person)[1], 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }

    /**
     * Open a purchase of a seat with a code or without: as a member signed in who pays with another card,
     * or as a visitor who types who they are.
     *
     * @param  Event  $event  The event.
     * @param  ?array{id: string, secret: string}  $code  The code; null for none.
     * @param  ?Person  $member  The member signed in; null for a visitor.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function buyWith(Event $event, ?array $code, ?Person $member = null, array $more = []): TestResponse
    {
        $body = [...($member === null ? $this->nonmember(['dateOfBirth' => $this->adultBirthday()]) : []), ...($code === null ? [] : ['walkInCode' => $code]), ...$more];

        return $this->buy($event, $body, $member === null ? [] : $this->signedIn(person: $member)[1]);
    }

    /**
     * Pay a purchase a call opened, at the stand-in payment company, and answer the registration it made.
     *
     * @param  TestResponse<Response>  $opened  The answer that opened it.
     * @param  ?Person  $member  The member signed in who pays; null for a visitor.
     */
    protected function paid(TestResponse $opened, ?Person $member = null): Registration
    {
        $purchaseId = (string) $opened->json('purchase.id');
        $this->pay($purchaseId, (string) $opened->json('secret'), headers: $member === null ? [] : $this->signedIn(person: $member)[1]);

        return $this->stored(Registration::class)->where('purchase_id', $this->purchase($purchaseId)->id)->sole();
    }

    /**
     * A day of birth of an adult, from the clock.
     */
    protected function adultBirthday(): string
    {
        return now()->subYears(30)->format('Y-m-d');
    }

    /**
     * Where a code stands, read with its secret.
     *
     * @param  array{id: string, secret: string}  $code  The code.
     */
    protected function statusOf(array $code): string
    {
        return (string) $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']))->assertStatus(200)->json('status');
    }

    /**
     * Hold an answer to a status, naming what was called when it differs.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  int  $status  The status it should have.
     * @param  string  $what  What was called.
     * @return TestResponse<Response>
     */
    protected function answered(TestResponse $response, int $status, string $what): TestResponse
    {
        $this->assertSame($status, $response->getStatusCode(), $what.': '.$response->getContent());

        return $response;
    }

    /**
     * Hold an answer to the one refusal of a code: the same status and the same words whatever the cause.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $cause  What the cause was.
     */
    protected function assertRefusedCode(TestResponse $response, string $cause): void
    {
        $this->assertSame(422, $response->getStatusCode(), $cause.': '.$response->getContent());
        $this->assertSame('walkInCodeRefused', $response->json('error.code'), $cause);
        $this->assertSame(self::REFUSED, $response->json('error.message'), $cause);
    }

    /**
     * A class of everyone whose course requires a certification, starting ten days from now.
     *
     * @param  int  $member  The member's price.
     */
    protected function requiringClass(int $member = 3000): Event
    {
        $details = $this->ground->twoPriceCourse($this->money($member), $this->money($member + 1500), $this->money(0));
        $course = $this->app->make(Courses::class)->record($details->id);
        $this->assertInstanceOf(Course::class, $course);
        $required = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, null, 60, 90, [], null, null));
        $this->assertInstanceOf(Certification::class, $required);
        $this->app->make(CourseCertifications::class)->setRequired($course, [$required]);

        return $this->events->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
    }

    /**
     * A published class ten days from now of a course that refreshes a certification nobody holds yet,
     * renewed by that refresher, and granted by no course.
     */
    protected function refresherClass(): Event
    {
        $details = $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(0));
        $course = $this->app->make(Courses::class)->record($details->id);
        $this->assertInstanceOf(Course::class, $course);
        $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, 30, 30, 30, [RenewalMethod::RefresherCourse], null, $course));

        return $this->events->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
    }

    /**
     * A person signed in with a saved method, who has signed the agreement and holds no membership.
     */
    protected function nonmemberWithCard(): Person
    {
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin, 'succeeded');
        $this->signAgreement($person);

        return $person;
    }

    /**
     * What a payer owes on every invoice raised to them.
     *
     * @param  Person  $payer  The payer.
     */
    protected function owedBy(Person $payer): int
    {
        $ledger = $this->app->make(LedgerReader::class);
        $owed = 0;
        foreach ($this->stored(Invoice::class)->where('payer_person_id', $payer->id)->get() as $invoice) {
            $this->assertInstanceOf(Invoice::class, $invoice);
            $owed += $ledger->view($invoice)->owed();
        }

        return $owed;
    }

    /**
     * Write a record's columns by hand, through its audited model, for a state nothing else here reaches.
     *
     * @param  Model  $record  The record.
     * @param  array<string, mixed>  $values  The columns to write.
     */
    protected function byHand(Model $record, array $values): void
    {
        DB::transaction(static function () use ($record, $values): void {
            $stored = $record::query()->whereKey($record->getKey())->firstOrFail();
            $stored->forceFill($values);
            $stored->save();
        });
    }

    /**
     * A purchase as stored, by the answer that opened it.
     *
     * @param  TestResponse<Response>  $opened  The answer.
     */
    protected function purchaseOf(TestResponse $opened): Purchase
    {
        return $this->purchase((string) $opened->json('purchase.id'));
    }
}
