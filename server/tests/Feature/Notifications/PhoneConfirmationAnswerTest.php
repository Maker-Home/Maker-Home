<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\ActorContext;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\Messages\AnswerPhoneConfirmationRequest;
use App\Jobs\Notifications\SendPhoneConfirmationCode;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\PhoneConfirmations;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;
use Tests\Support\RateLimits\GuessesCountedOnce;

/**
 * Answering the code texted to a phone number, through its operation (docs/design.md SEC-14, MSG-9,
 * API-13, LOG-3, SEC-10): called by a first-party frontend of the test's own, with its marked key and the
 * person's token, for a browser signed in to the token's sign-in session, with the real permission
 * function. A right answer confirms the number and a second press does nothing; a wrong one is refused
 * naming the code, written as a refused credential against the caller's address and counted once, as a
 * failure of the class by person, so another person at the same address is not held; another person's id is answered as an id nobody has; a field the operation does not
 * declare is refused; a call that does not come through a first-party frontend is refused; and the code
 * is in no row, no record of the message, no log line, no audit entry and no answer.
 */
final class PhoneConfirmationAnswerTest extends FirstPartyTestCase
{
    use GuessesCountedOnce;

    /** The tables a code could reach. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'jobs', 'failed_jobs', 'idempotency_keys', 'messages', 'phone_confirmation_codes', 'contact_points'];

    /** How many addresses this run has handed out. */
    private static int $addresses = 0;

    private MemoryLogger $log;

    private TransportOutbox $outbox;

    /** The address this test states for the person. */
    private string $address = '';

    /**
     * Each leak table's highest id when the test began, so only this test's rows are searched.
     *
     * @var array<string, int>
     */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $this->outbox);
        $this->address = '2001:db8:64:'.dechex(++self::$addresses).'::1';
        $this->texts();
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    public function test_a_right_answer_confirms_the_number_and_a_second_press_does_nothing(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6401');
        $code = $this->codeTexted($as);

        $right = $this->answer($as, ['code' => substr($code, 0, 3).' '.substr($code, 3)]);
        $again = $this->answer($as, ['code' => $code]);

        $right->assertStatus(200)->assertJsonPath('phone', '+15550306401')->assertJsonPath('confirmed', true)->assertJsonPath('codeExpiresAt', null);
        $this->assertSame(['phone', 'confirmed', 'codeExpiresAt'], array_keys((array) $right->json()));
        $again->assertStatus(200)->assertJsonPath('confirmed', true);
        $this->assertNotNull($this->phonePoint($as['person'])->confirmed_at);
    }

    public function test_a_wrong_answer_is_refused_naming_the_code_and_leaves_the_code_standing(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6402');
        $code = $this->codeTexted($as);

        $wrong = $this->answer($as, ['code' => $code === '000000' ? '111111' : '000000']);

        $wrong->assertStatus(422)->assertJsonPath('error.code', 'phoneCodeWrong')->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->assertSame(1, (int) DB::table('phone_confirmation_codes')->where('person_id', $as['person']->id)->value('wrong_answers'), 'The wrong answer is counted though the call was refused.');
        $this->assertNull($this->phonePoint($as['person'])->confirmed_at);
        $this->answer($as, ['code' => $code])->assertStatus(200)->assertJsonPath('confirmed', true);
    }

    public function test_a_wrong_answer_is_written_once_and_counted_once_as_a_failure_of_the_persons_class(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6407');
        $other = $this->signedInWithPhone('+1 555 030 6408');
        $code = $this->codeTexted($as);
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->countGuessesOf(RateLimitClass::SignedInMember);

        $this->assertEachGuessCountedOnce(
            $this->address,
            fn (): TestResponse => $this->answer($as, ['code' => $wrong]),
            [422, 'phoneCodeWrong'],
            fn (): TestResponse => $this->answer($as, ['code' => $code]),
            200,
            $wrong,
            fn (): int => $this->phonePoint($as['person'])->confirmed_at === null ? 0 : 1,
            fn (): TestResponse => $this->answer($other, ['code' => $wrong]),
        );
    }

    public function test_with_no_code_asked_an_answer_is_refused_as_run_out(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6403');

        $this->answer($as, ['code' => '123456'])->assertStatus(409)->assertJsonPath('error.code', 'phoneCodeRanOut');
    }

    public function test_another_persons_code_is_answered_as_for_nobody_and_an_undeclared_field_is_refused(): void
    {
        $subject = $this->signedInWithPhone('+1 555 030 6404');
        $code = $this->codeTexted($subject);
        $stranger = $this->signedInWithPhone('+1 555 030 6405');
        $unknown = $this->app->make(PublicIdGenerator::class)->next()->value;

        $missing = $this->callOperation('POST', "/api/v1/people/{$unknown}/phoneConfirmations/answer", ['code' => $code], $this->headers($stranger));
        $this->app->forgetInstance(AnswerPhoneConfirmationRequest::class);
        $notTheirs = $this->callOperation('POST', "/api/v1/people/{$subject['person']->public_id}/phoneConfirmations/answer", ['code' => $code], $this->headers($stranger));
        $this->app->forgetInstance(AnswerPhoneConfirmationRequest::class);
        $field = $this->answer($subject, ['code' => $code, 'phone' => '+1 555 030 0000']);

        $missing->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $notTheirs->assertStatus(403);
        $this->assertSame($missing->json('error'), $notTheirs->json('error'), 'Another person\'s code is answered as no person.');
        $field->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['phone']]]);
        $this->assertNull($this->phonePoint($subject['person'])->confirmed_at, 'Nothing the stranger sent confirmed it.');
        $this->assertSame(0, (int) DB::table('phone_confirmation_codes')->where('person_id', $subject['person']->id)->value('wrong_answers'), 'Nothing the stranger sent was counted against the code.');
        $this->answer($subject, ['code' => $code])->assertStatus(200)->assertJsonPath('confirmed', true);
    }

    public function test_an_answer_that_does_not_come_through_a_first_party_frontend_is_refused(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6406');
        $code = $this->codeTexted($as);

        $alone = $this->callOperation('POST', "/api/v1/people/{$as['person']->public_id}/phoneConfirmations/answer", ['code' => $code], $as['token']);

        $this->assertContains($alone->status(), [400, 401, 403]);
        $this->assertNull($this->phonePoint($as['person'])->confirmed_at);
    }

    public function test_the_code_is_in_no_row_record_log_line_audit_entry_or_answer(): void
    {
        $as = $this->signedInWithPhone('+1 555 030 6407');
        $asked = $this->ask($as);
        $this->runJob($as['person']);
        $code = $this->lastCode();
        $wrong = $this->answer($as, ['code' => $code === '000000' ? '111111' : '000000']);
        $right = $this->answer($as, ['code' => $code]);

        $right->assertStatus(200);
        $everything = [(string) json_encode($this->log->entries()), (string) $asked->getContent(), (string) $wrong->getContent(), (string) $right->getContent()];
        foreach (self::LEAK_TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        $word = '/(?<![0-9])'.$code.'(?![0-9])/';
        foreach ($everything as $text) {
            $this->assertDoesNotMatchRegularExpression($word, $text, 'The code is kept or shown.');
        }
    }

    /**
     * Destination a text transport of the test's own, in use, as an admin would.
     */
    private function texts(): InstalledPlugin
    {
        $folders = new TestPluginFolders;
        $name = $folders->place([...RecordingTransport::placedWith(['carriesText']), 'abilities' => ['carriesText'], 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertInstanceOf(InstalledPlugin::class, $installed);
        $administration = $this->app->make(PluginAdministration::class);
        $plugin = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $plugin);

        return $plugin;
    }

    /**
     * A person signed in through the test's frontend, with a number for messages not yet confirmed.
     *
     * @param  string  $number  The number as written.
     * @return array{person: Person, handle: string, token: array<string, string>}
     */
    private function signedInWithPhone(string $number): array
    {
        $signedIn = $this->callers->signedIn();
        $this->app->make(PersonRepository::class)->updateDetails($signedIn['person'], new UpdateDetailsRequest(changesPhone: true, phone: $number));

        return [
            'person' => $signedIn['person'],
            'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session']),
            'token' => $signedIn['headers'],
        ];
    }

    /**
     * The headers of a call through the test's frontend for a signed-in browser.
     *
     * @param  array{person: Person, handle: string, token: array<string, string>}  $as  Who calls.
     * @return array<string, string>
     */
    private function headers(array $as): array
    {
        return $this->frontend->headers($as['handle'], [...$as['token'], TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->address]);
    }

    /**
     * Ask for a code through the frontend.
     *
     * @param  array{person: Person, handle: string, token: array<string, string>}  $as  Who asks.
     * @return TestResponse<Response>
     */
    private function ask(array $as): TestResponse
    {
        return $this->callOperation('POST', "/api/v1/people/{$as['person']->public_id}/phoneConfirmations", null, $this->headers($as))->assertStatus(202);
    }

    /**
     * Answer through the frontend.
     *
     * @param  array{person: Person, handle: string, token: array<string, string>}  $as  Who answers.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    private function answer(array $as, array $body): TestResponse
    {
        $response = $this->callOperation('POST', "/api/v1/people/{$as['person']->public_id}/phoneConfirmations/answer", $body, $this->headers($as));
        $this->app->forgetInstance(AnswerPhoneConfirmationRequest::class);

        return $response;
    }

    /**
     * Ask for a code, run its job and give the code texted.
     *
     * @param  array{person: Person, handle: string, token: array<string, string>}  $as  Who asks.
     */
    private function codeTexted(array $as): string
    {
        $this->ask($as);
        $this->runJob($as['person']);

        return $this->lastCode();
    }

    /**
     * Run the last job pushed to text a person a code, as the worker would.
     *
     * @param  Person  $person  The person.
     */
    private function runJob(Person $person): void
    {
        $last = null;
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $pushed = is_string($command) ? unserialize($command, ['allowed_classes' => [SendPhoneConfirmationCode::class]]) : null;
            if ($pushed instanceof SendPhoneConfirmationCode && $pushed->personId === $person->public_id) {
                $last = $pushed;
            }
        }
        $this->assertInstanceOf(SendPhoneConfirmationCode::class, $last, 'A job was pushed to text the code.');
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:sendPhoneConfirmationCode'), function () use ($last): bool {
            $last->handle($this->app->make(PhoneConfirmations::class));

            return true;
        });
    }

    /**
     * The code in the last text carried.
     */
    private function lastCode(): string
    {
        $this->assertNotSame([], $this->outbox->carried, 'A text was carried.');
        if (preg_match('/(?<![0-9])([0-9]{6})(?![0-9])/', $this->outbox->carried[count($this->outbox->carried) - 1]['message']->text, $found) !== 1) {
            $this->fail('The text carries six digits.');
        }

        return $found[1];
    }

    /**
     * The person's number for messages, read again.
     *
     * @param  Person  $person  The person.
     */
    private function phonePoint(Person $person): ContactPoint
    {
        return (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
    }
}
