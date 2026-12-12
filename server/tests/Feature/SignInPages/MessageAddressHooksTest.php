<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\Notifications\Notifier;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Area;
use App\Models\People\Person;
use App\Support\Hooks\HookQueue;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\People\PeopleOperationsTestCase;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * The link that confirms an address for messages, through the hooks' outbox and the queue, as the
 * operations that change a person announce it (docs/design.md SEC-14, NTF-7, R80, R242, MIG-22): the
 * listener is registered on `person.created` and `person.updated`; a person's own change of email and a
 * person made with an address are each sent one link; a change of the phone alone sends none; a person
 * made with an address the import vouches for sends none; an address another person signs in with is
 * sent none; and one person is sent no more than the day's number of such links.
 */
final class MessageAddressHooksTest extends PeopleOperationsTestCase
{
    private RecordingNotifier $notifier;

    private string $hookQueue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->hookQueue = 'messageAddressHooks'.Str::random(12);
        $this->swap(HookQueue::class, new HookQueue($this->hookQueue, $this->hookQueue.'-deliveries'));
        $this->app->forgetInstance(HookAnnouncer::class);
        foreach ([SuspensionRepository::class, PersonRepository::class, SignInAddressRepository::class, PersonMerger::class, GuardianshipRepository::class, HouseholdRepository::class] as $holdsAnnouncer) {
            $this->app->forgetInstance($holdsAnnouncer);
        }
    }

    public function test_a_persons_own_change_of_email_through_the_api_sends_one_link_to_the_typed_address(): void
    {
        $person = $this->person();
        $typed = 'typed-'.Str::lower(Str::random(10)).'@example.org';

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => $typed], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(200);
        $this->workHooks();

        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed));
    }

    public function test_a_person_made_with_an_address_through_the_api_is_sent_one_link(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $typed = 'made-'.Str::lower(Str::random(10)).'@example.org';

        $this->callOperation('POST', '/api/v1/people', ['legalName' => 'Sample Person', 'email' => $typed], $as)->assertStatus(201);
        $this->workHooks();

        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed));
    }

    public function test_a_change_of_the_phone_alone_sends_no_link(): void
    {
        $person = $this->person();
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => 'first-'.Str::lower(Str::random(10)).'@example.org'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(200);
        $this->workHooks();
        $this->assertSame(1, $this->linksSent());

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 555 010 0042'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(200);
        $this->workHooks();

        $this->assertSame(1, $this->linksSent());
    }

    public function test_a_person_made_with_an_address_the_import_vouches_for_is_sent_no_link(): void
    {
        $brought = 'brought-'.Str::lower(Str::random(10)).'@example.org';
        $this->asSomeone(fn (): Person => DB::transaction(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson('Brought In', email: $brought, emailConfirmed: true))));
        $this->workHooks();

        $this->assertSame([], $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $brought));
    }

    public function test_an_address_another_person_signs_in_with_is_sent_no_link_and_the_answer_is_the_same(): void
    {
        $other = $this->person();
        $theirs = 'theirs-'.Str::lower(Str::random(10)).'@example.org';
        $this->asSomeone(fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(SignInAddressRepository::class)->changeOwnAddress($other, $theirs)));
        $person = $this->person();
        $free = 'free-'.Str::lower(Str::random(10)).'@example.org';

        $taken = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => $theirs], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(200);
        $this->workHooks();
        $second = $this->person();
        $notTaken = $this->callOperation('PATCH', '/api/v1/people/'.$second->public_id, ['email' => $free], $this->withTagOf('/api/v1/people/'.$second->public_id, $this->signedIn($second)))->assertStatus(200);
        $this->workHooks();

        $this->assertSame([], $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $theirs));
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $free));
        $this->assertSame(array_keys((array) $notTaken->json()), array_keys((array) $taken->json()), 'The answer has the same shape.');
    }

    public function test_past_the_days_number_a_newly_typed_address_gets_no_link_and_the_next_days_first_does(): void
    {
        $this->settings->set(SignInPagesSettings::MESSAGE_ADDRESS_LINKS_PER_PERSON_PER_DAY, 2);
        $person = $this->person();
        $typed = [];
        foreach (range(1, 4) as $change) {
            $typed[$change] = 'many-'.$change.'-'.Str::lower(Str::random(10)).'@example.org';
            $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => $typed[$change]], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($person)))->assertStatus(200);
            $this->workHooks();
            if ($change === 3) {
                $this->travel(1)->days();
                $this->travel(1)->minutes();
            }
        }

        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed[1]));
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed[2]));
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed[3]), 'Past the day\'s number nothing is sent.');
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::MESSAGE_ADDRESS_LINK, $typed[4]), 'The next day\'s first is sent.');
    }

    /**
     * How many links that confirm an address for messages were sent in this test.
     */
    private function linksSent(): int
    {
        return count(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === SignInPagesNotices::MESSAGE_ADDRESS_LINK));
    }

    /**
     * Work the test's hook queue until no job on it is due, as a worker does. A job put back to be tried
     * later is left: another part's listener waits so for an outside system it could not ask now, such as
     * a chat transport another test left in use.
     */
    private function workHooks(): void
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->hookQueue)->where('available_at', '<=', now()->getTimestamp())->exists()) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->hookQueue, '--once' => true, '--sleep' => 0, '--tries' => 1]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(50, $taken, 'The job queue drains.');
        }
        $this->assertSame(0, DB::table('failed_jobs')->where('queue', $this->hookQueue)->count(), 'No job failed.');
    }
}
