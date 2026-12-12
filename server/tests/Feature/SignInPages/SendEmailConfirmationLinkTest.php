<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Services\SignInPages\PasswordChanges;
use App\Services\SignInPages\SignInLinks;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\People\PeopleOperationsTestCase;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * sendEmailConfirmationLink (docs/design.md SEC-14, R80): a person whose address for messages is not yet
 * known to be theirs asks again for the link that confirms it, and a new one is sent from the worker; an
 * address that is confirmed, or that they sign in with, is sent none, and the answer is the same; another
 * person's record is refused as an id of nobody is; and the person's answer says whether the address is
 * confirmed. A new password leaves the link working.
 */
final class SendEmailConfirmationLinkTest extends PeopleOperationsTestCase
{
    private RecordingNotifier $notifier;

    private SignInPagesQueue $queue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->queue = new SignInPagesQueue('emailConfirmation'.Str::random(12));
        $this->swap(SignInPagesQueue::class, $this->queue);
    }

    public function test_an_address_not_yet_confirmed_is_sent_a_new_link_and_the_person_reads_that_it_is_not_confirmed(): void
    {
        $person = $this->person();
        $typed = $this->typedFor($person);
        $as = $this->signedIn($person);
        $this->assertFalse($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json('emailConfirmed'));

        $response = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/sendEmailConfirmationLink', headers: $as);
        $response->assertStatus(202);
        $this->assertSame('', (string) $response->getContent());
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed), 'Nothing is sent inside the call.');
        $this->workQueue();

        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed));
        $this->asSomeone(fn (): bool => DB::transaction(fn (): bool => $this->app->make(PersonRepository::class)->confirmEmail($person, $typed)));
        $this->assertTrue($this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json('emailConfirmed'));
    }

    public function test_a_confirmed_address_is_sent_nothing_and_answered_the_same(): void
    {
        $person = $this->person();
        $typed = $this->typedFor($person);
        $this->asSomeone(fn (): bool => DB::transaction(fn (): bool => $this->app->make(PersonRepository::class)->confirmEmail($person, $typed)));

        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/sendEmailConfirmationLink', headers: $this->signedIn($person))->assertStatus(202);
        $this->workQueue();

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_another_persons_record_is_refused_as_an_id_of_nobody_and_sends_nothing(): void
    {
        $person = $this->person();
        $this->typedFor($person);
        $stranger = $this->person();

        $refused = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/sendEmailConfirmationLink', headers: $this->signedIn($stranger))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/sendEmailConfirmationLink', headers: $this->signedIn($stranger))->assertStatus(403);
        $this->assertSame($nobody->json('error'), $refused->json('error'));
        $this->workQueue();

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_field_the_operation_does_not_declare_is_refused_and_sends_nothing(): void
    {
        $person = $this->person();
        $this->typedFor($person);

        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/sendEmailConfirmationLink', ['address' => 'elsewhere@example.org'], $this->signedIn($person))->assertStatus(400);
        $this->workQueue();

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_new_password_leaves_the_link_that_confirms_the_address_working(): void
    {
        $person = $this->person();
        $typed = $this->typedFor($person);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/sendEmailConfirmationLink', headers: $this->signedIn($person))->assertStatus(202);
        $this->workQueue();
        $link = $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed)[0]->secrets['link'] ?? '';
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $secret = $query['secret'] ?? '';
        $this->assertIsString($secret);

        $this->asSomeone(function () use ($person): bool {
            $this->app->make(PasswordChanges::class)->change($person, 'a new password of theirs', null, Request::create('/signIn/newPassword', 'POST'));

            return true;
        });

        $this->assertNotNull($this->app->make(SignInLinks::class)->opened($secret), 'The link still works.');
    }

    /**
     * Give a person an address for messages, as typed here, unconfirmed.
     *
     * @param  Person  $person  The person.
     * @return string The address.
     */
    private function typedFor(Person $person): string
    {
        $typed = 'typed-'.Str::lower(Str::random(10)).'@example.org';
        $this->asSomeone(fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(changesEmail: true, email: $typed))));

        return $typed;
    }

    /**
     * Work the test's queue of the sign-in pages until it is empty, as a worker does.
     */
    private function workQueue(): void
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue->name)->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue->name, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(50, $taken, 'The job queue drains.');
        }
    }
}
