<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Jobs\Notifications\SendPhoneConfirmationCode;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\PhoneConfirmations;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\PhoneConfirmationState;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The base of the tests of confirming a phone number by a texted code (docs/design.md SEC-14, MSG-9): the
 * base of what people choose about notifications, a text transport of the test's own in use unless a test
 * says otherwise, and the person asking for a code through its operation, the job that texts it run as the
 * worker runs it, and the answer given through the service, as the first-party operation gives it, from an
 * address of the test's own.
 */
abstract class PhoneConfirmationTestCase extends NotificationChoicesTestCase
{
    /** The address the answers in these tests come from. */
    protected const string ADDRESS = '198.51.100.64';

    /** The text transport in use. */
    protected ?InstalledPlugin $texts = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->texts = $this->transport(['carriesText']);
    }

    /**
     * A person signed in who may ask for a code to their own number and answer it: the two permissions a
     * person holds for their own record, which the test's permission function is told outright.
     *
     * @param  ?Person  $person  Who; a new adult when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function asker(?Person $person = null): array
    {
        return $this->signedIn([Permission::MessagesPhoneConfirmationMineCreate, Permission::MessagesPhoneConfirmationMineAnswer], TokenScope::Everything, $person);
    }

    /**
     * Ask for a code through the operation.
     *
     * @param  Person  $person  Whose number.
     * @param  array<string, string>  $headers  Who asks.
     * @param  ?array<string, mixed>  $body  A body to send; none when null.
     * @return TestResponse<Response>
     */
    protected function ask(Person $person, array $headers, ?array $body = null): TestResponse
    {
        return $this->callOperation('POST', "/api/v1/people/{$person->public_id}/phoneConfirmations", $body, $headers);
    }

    /**
     * The jobs pushed to text a code to a person, in the order they were pushed.
     *
     * @param  Person  $person  The person.
     * @return list<SendPhoneConfirmationCode>
     */
    protected function queuedFor(Person $person): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $pushed = is_string($command) ? unserialize($command, ['allowed_classes' => [SendPhoneConfirmationCode::class]]) : null;
            if ($pushed instanceof SendPhoneConfirmationCode && $pushed->personId === $person->public_id) {
                $jobs[] = $pushed;
            }
        }

        return $jobs;
    }

    /**
     * Run the last job pushed for a person, as the worker would.
     *
     * @param  Person  $person  The person.
     */
    protected function runLastJob(Person $person): void
    {
        $jobs = $this->queuedFor($person);
        $this->assertNotSame([], $jobs, 'A job was pushed to text the code.');
        $job = $jobs[count($jobs) - 1];
        $this->asJob(function () use ($job): void {
            $job->handle($this->app->make(PhoneConfirmations::class));
        });
    }

    /**
     * Ask for a code, run the job and give the code the transport carried.
     *
     * @param  Person  $person  Whose number.
     * @param  array<string, string>  $headers  Who asks.
     */
    protected function codeTexted(Person $person, array $headers): string
    {
        $this->ask($person, $headers)->assertStatus(202);
        $this->runLastJob($person);

        return $this->lastCode();
    }

    /**
     * The code in the last text the transports carried.
     */
    protected function lastCode(): string
    {
        $this->assertNotSame([], $this->outbox->carried, 'A text was carried.');
        $text = $this->outbox->carried[count($this->outbox->carried) - 1]['message']->text;
        if (preg_match('/(?<![0-9])([0-9]{6})(?![0-9])/', $text, $found) !== 1) {
            $this->fail('The text carries six digits.');
        }

        return $found[1];
    }

    /**
     * Answer a code through the service, as the operation does, outside any transaction.
     *
     * @param  Person  $person  Whose number.
     * @param  string  $code  The code typed.
     * @param  string  $address  The address the answer comes from.
     */
    protected function answer(Person $person, string $code, string $address = self::ADDRESS): PhoneConfirmationState|Refusal
    {
        return $this->app->make(PhoneConfirmations::class)->answer($person, $code, $address);
    }

    /**
     * The person's number for messages, read again.
     *
     * @param  Person  $person  The person.
     */
    protected function phonePoint(Person $person): ContactPoint
    {
        return (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('type', 'phone')->where('for_messages', true)->firstOrFail();
    }

    /**
     * The code of a refusal, or of an answer that is no refusal, as text.
     *
     * @param  PhoneConfirmationState|Refusal  $answer  The answer.
     */
    protected static function outcome(PhoneConfirmationState|Refusal $answer): string
    {
        return match (true) {
            $answer instanceof Refusal => $answer->code->value,
            default => $answer->confirmed ? 'confirmed' : 'asked',
        };
    }
}
