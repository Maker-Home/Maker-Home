<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Certifications\RenewalMethod;
use App\Http\Requests\Registrations\ReadWalkInCodeRequest;
use App\Models\Certifications\Certification;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\Certifications;
use App\Services\Ledger\LedgerReader;
use App\Services\Programs\ProgramCertifications;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Sessions\SessionInstructors;
use App\Support\Certifications\CertificationDetails;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Registrations\QuotedRegistrations;

/**
 * The base of the tests of registering with a walk-in code (EVT-40, W-127).
 *
 * It gives each test an instructor's press through the API, and the person's two ways of registering with the code it
 * made, a member's saved method and a purchase paid at the checkout, signed in or not, beside the classes each lifted
 * check needs.
 */
abstract class WalkInsTestCase extends WaitlistTestCase
{
    /** The words of every refusal of a code. */
    protected const string REFUSED = 'This code no longer works. Ask the instructor for a new one.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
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
        $this->app->forgetInstance(ReadWalkInCodeRequest::class);

        return $response;
    }

    /**
     * Make people teach a session, each put on its program's list of instructors first where its program is a
     * class: a session of an event names its hosts from the whole roll (CERT-11).
     *
     * @param  Session  $session  The session.
     * @param  list<Person>  $people  Who teaches it.
     */
    protected function teach(Session $session, array $people): void
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->firstOrFail();
        if ($program->isClass()) {
            foreach ($people as $person) {
                $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $person));
            }
        }
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, $people));
    }

    /**
     * An instructor of a session presses Add a walk-in: they are made one of its instructors where none is given.
     *
     * @param  Session  $session  The session.
     * @param  ?Person  $teacher  Who presses, who teaches it already; a new instructor when null.
     * @return array{id: string, secret: string} The code's id and secret.
     */
    protected function code(Session $session, ?Person $teacher = null): array
    {
        if ($teacher === null) {
            $teacher = $this->people->withSignIn();
            $this->teach($session, [$teacher]);
        }
        $made = $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/walkInCodes', null, [...$this->signedIn(person: $teacher)[1], 'Idempotency-Key' => 'walk-in-'.self::idempotencyKey()]);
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
     * @param  Session  $session  The session.
     * @param  ?array{id: string, secret: string}  $code  The code; null for none.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function registerWith(Person $person, Session $session, ?array $code, array $more = []): TestResponse
    {
        $shown = $code === null || array_key_exists('expectedTotal', $more) ? null : $this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']), headers: $this->signedIn(person: $person)[1])->json('amountDue');
        $quoted = $code !== null || array_key_exists('expectedTotal', $more) ? [] : $this->shownTotal($session, $person, $more['attendeeIds'] ?? [], $more['code'] ?? null, $more['donation'] ?? null, $more['pricingLevelIds'] ?? []);
        $body = ['sessionId' => $session->public_id, ...($code === null ? [] : ['walkInCode' => $code]), ...($code === null || array_key_exists('expectedTotal', $more) ? [] : ['expectedTotal' => is_array($shown) ? $shown : ['amount' => 0, 'currency' => self::CURRENCY]]), ...$quoted, ...$more];

        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', $body, [...$this->signedIn(person: $person)[1], 'Idempotency-Key' => 'register-'.self::idempotencyKey()]);
    }

    /**
     * Open a purchase of a seat with a code or without: as a member signed in who pays with another card,
     * or as a visitor who types who they are.
     *
     * @param  Session  $session  The session.
     * @param  ?array{id: string, secret: string}  $code  The code; null for none.
     * @param  ?Person  $member  The member signed in; null for a visitor.
     * @param  array<string, mixed>  $more  More of the body.
     * @return TestResponse<Response>
     */
    protected function buyWith(Session $session, ?array $code, ?Person $member = null, array $more = []): TestResponse
    {
        $body = [...($member === null ? $this->nonmember(['dateOfBirth' => $this->adultBirthday()]) : []), ...($code === null ? [] : ['walkInCode' => $code]), ...$more];

        return $this->buy($session, $body, $member === null ? [] : $this->signedIn(person: $member)[1]);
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
        return (string) $this->callOperation('GET', '/api/v1/walkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']))->assertStatus(200)->json('status');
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
     * A class of everyone whose program requires a certification, starting ten days from now.
     *
     * @param  int  $member  The member's price.
     */
    protected function requiringClass(int $member = 3000): Session
    {
        $details = $this->ground->twoPriceProgram($this->money($member), $this->money($member + 1500), $this->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $required = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, null, 60, 90, [], null, null));
        $this->assertInstanceOf(Certification::class, $required);
        $this->app->make(ProgramCertifications::class)->setRequired($program, [$required]);

        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
    }

    /**
     * A published session ten days from now of a program that refreshes a certification nobody holds yet,
     * renewed by that refresher, and granted by no program.
     */
    protected function refresherClass(): Session
    {
        $details = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $this->app->make(Certifications::class)->create(new CertificationDetails('Sample certification '.bin2hex(random_bytes(3)), '', null, 30, 30, 30, [RenewalMethod::RefresherProgram], null, $program));

        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $details, $this->at(10));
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
