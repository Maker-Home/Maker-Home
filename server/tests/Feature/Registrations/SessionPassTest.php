<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessRegistrations;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Resources\Registrations\Registration as RegistrationResource;
use App\Jobs\Registrations\SendNewSessionPass;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPass;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationLinks;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\SessionPasses;
use App\Services\Registrations\SessionPassNotices;
use App\Services\Registrations\SessionPassSentences;
use App\Services\Registrations\SessionPurchaseNotices;
use App\Support\Api\EntityTagHeader;
use App\Support\Notifications\NotificationTarget;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\TableText;

/**
 * The session pass issued (docs/design.md EVT-33, EVT-35, SEC-36, R42, R57, R278, D303): each confirmation
 * of a seat priced as a nonmember's carries "Your pass for the day:" and the link of the page that shows
 * it, several seats labeled; a member's seat carries none; the pass is made in the worker and only its
 * fingerprint is kept, in no record, log, job or audit entry; a send tried again issues one more and stops
 * none; and a new pass, sent to the address the confirmation went to, stops the old one. A session's roster
 * answers when each registration's pass that works was issued, as its read does, read for a page of fifty in
 * the statements of five. Its tests that take seconds are in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class SessionPassTest extends SessionPurchasesTestCase
{
    /** The pass's text, as a link carries it after `#`. */
    private const string PASS_PATTERN = '#'.self::FRONTEND.RegistrationLinks::PASS_PATH.'\?event=([A-Za-z0-9]+)\#(mhp_[0-9A-Za-z]{43})#';

    public function test_a_nonmembers_confirmation_carries_a_pass_that_is_kept_only_as_its_fingerprint(): void
    {
        $log = $this->recordedLog();
        [$registration, $email] = $this->bought();

        $sent = $this->notifier->to(SessionPurchaseNotices::CONFIRMED, $email);
        $this->assertCount(1, $sent);
        $sentence = $sent[0]->secrets[SessionPassSentences::PARAMETER] ?? '';
        $this->assertStringStartsWith('Your pass for the day: '.self::FRONTEND.'/registrations/pass?event=', $sentence);
        [$sessionId, $text] = $this->passIn($sentence);
        $this->assertSame($this->stored(Session::class)->whereKey($registration->session_id)->value('public_id'), $sessionId, 'The link names the event.');
        $this->assertArrayNotHasKey(SessionPassSentences::PARAMETER, $sent[0]->parameters, 'The pass is a secret value, never a plain one.');

        $pass = $this->passesOf($registration)[0];
        $this->assertSame(hash('sha256', $text), $pass->fingerprint);
        $this->assertNull($pass->replaced_at);
        $this->assertTrue(TableText::anyHolds(['session_passes'], $pass->fingerprint), 'The search looks where the fingerprint is kept.');
        $this->assertFalse(TableText::anyHolds(['session_passes', 'jobs', 'failed_jobs', 'audit_entries', 'messages', 'hook_outbox', 'registrations'], $text), 'The pass is in no record, job, audit entry or message record.');
        $this->assertFalse(TableText::anyHolds(['audit_entries', 'jobs'], $pass->fingerprint), 'Its fingerprint is a secret to the audit trail.');
        $this->assertContains('Session pass issued', $log->messages('info'), 'The log looked where a pass is told of.');
        $this->assertStringNotContainsString($text, json_encode($log->entries(), JSON_THROW_ON_ERROR), 'The log names a pass by its id alone.');
        $this->assertNotNull($this->readOf($registration)->passIssuedAt, 'The registration says when its pass was issued.');
    }

    public function test_each_of_several_seats_is_given_a_pass_of_its_own_labeled_as_its_link_that_manages_it(): void
    {
        $born = CarbonImmutable::now()->utc();
        [$registration, $email] = $this->bought(['dateOfBirth' => $born->subYears(40)->format('Y-m-d'), 'children' => [['name' => 'Sample Child', 'dateOfBirth' => $born->subYears(10)->format('Y-m-d')]]], 2);

        $values = $this->notifier->to(SessionPurchaseNotices::CONFIRMED, $email)[0];
        $sentence = $values->secrets[SessionPassSentences::PARAMETER] ?? '';
        $this->assertSame(2, preg_match_all(self::PASS_PATTERN, $sentence, $found));
        $this->assertStringStartsWith('Your pass for the day, seat 1: ', $sentence);
        $this->assertStringContainsString(' Your pass for the day, seat 2: ', $sentence);
        $this->assertStringContainsString('seat 1: ', $values->secrets['manage'] ?? '', 'The links that manage them are labeled the same way.');
        $this->assertCount(2, array_unique($found[2]), 'Each seat has a pass of its own.');
        $seats = array_values($this->stored(Registration::class)->where('purchase_id', $registration->purchase_id)->orderBy('id')->get()->all());
        $this->assertSame([hash('sha256', $found[2][0])], array_map(static fn (SessionPass $pass): string => $pass->fingerprint, $this->passesOf($seats[0])));
        $this->assertSame([hash('sha256', $found[2][1])], array_map(static fn (SessionPass $pass): string => $pass->fingerprint, $this->passesOf($seats[1])));
    }

    public function test_a_members_seat_is_given_no_pass_and_a_new_one_is_refused_for_it(): void
    {
        $member = $this->member();
        $registration = $this->registrations->registered($this->membersClass(price: 0), $member)->registrations[0];
        $this->assertSame('member', $registration->price_for->value);

        $this->assertCount(1, $this->runJobs(SendRegistrationNotice::class, $registration->public_id));

        $sent = $this->sentOf(RegistrationNotices::REGISTERED, $registration->public_id);
        $this->assertSame('', $sent->secrets[SessionPassSentences::PARAMETER] ?? null, 'A member\'s confirmation carries no pass: they show their badge.');
        $this->assertSame('', $sent->secrets[RegistrationNotices::CONFIRM] ?? null, 'Nor a button: they registered signed in.');
        $this->assertSame([], $this->passesOf($registration));
        [, $as] = $this->signedIn(person: $member);
        $refused = $this->callOperationFromRead('POST', $this->passesPath($registration), [], [...$as, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value]);
        $refused->assertStatus(422)->assertJsonPath('error.code', 'passNotIssued');
        $this->assertRespondsAsDeclared($refused);
        $this->assertSame(0, $this->jobsOf(SendNewSessionPass::class, $registration->public_id));
    }

    public function test_a_nonmember_an_admin_registers_is_told_with_a_pass_and_a_send_tried_again_stops_none(): void
    {
        $registration = $this->registrations->byAdmin($this->twoPriceClass(), $this->people->person(), $this->people->person());
        $this->assertSame('nonmember', $registration->price_for->value);
        $this->assertNotNull($registration->confirmed_at);

        $jobs = $this->runJobs(SendRegistrationNotice::class, $registration->public_id);
        $this->assertCount(1, $jobs);
        $this->runAgain($jobs[0]);

        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === RegistrationNotices::REGISTERED && str_contains($sent['origin'], $registration->public_id)));
        $this->assertCount(2, $sent, 'The send was tried again.');
        $texts = array_map(fn (array $sent): string => $this->passIn($sent['target']->secrets[SessionPassSentences::PARAMETER] ?? '')[1], $sent);
        $passes = $this->passesOf($registration);
        $this->assertCount(2, $passes, 'A send tried again issues one more.');
        $this->assertSame(array_map(static fn (string $text): string => hash('sha256', $text), $texts), array_map(static fn (SessionPass $pass): string => $pass->fingerprint, $passes));
        $this->assertSame([null, null], array_map(static fn (SessionPass $pass): ?CarbonImmutable => $pass->replaced_at, $passes), 'The pass that was delivered first keeps working.');
    }

    public function test_a_nonmember_an_admin_registers_is_sent_the_button_that_proves_the_address_and_its_press_proves_it(): void
    {
        $person = $this->people->person();
        $registration = $this->registrations->byAdmin($this->twoPriceClass(), $person, $this->people->person());
        $this->assertCount(1, $this->runJobs(SendRegistrationNotice::class, $registration->public_id));
        $sent = $this->sentOf(RegistrationNotices::REGISTERED, $registration->public_id);
        $sentence = $sent->secrets[RegistrationNotices::CONFIRM] ?? '';
        $this->assertStringStartsWith(RegistrationNotices::CONFIRM_WORDS.' '.self::FRONTEND.RegistrationLinks::CONFIRM_ADDRESS_PATH.'?secret=', $sentence);
        $this->assertArrayNotHasKey(RegistrationNotices::CONFIRM, $sent->parameters, 'The link is a secret value, never a plain one.');
        $token = $this->exchanged($this->secretIn($sentence, RegistrationLinks::CONFIRM_ADDRESS_PATH));
        $path = '/api/v1/registrations/'.$registration->public_id.'/confirmAddress';
        $reader = $this->app->make(AccessRegistrations::class);
        $this->assertFalse($reader->listConfirmed($person, $this->at(10))[0]->addressProven ?? true, 'Not before the press.');

        $first = $this->callOperationFromRead('POST', $path, null, $token)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('account', 'notLinked');

        $proven = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertInstanceOf(Registration::class, $proven);
        $this->assertNotNull($proven->address_confirmed_at, 'The press proves it, with no purchase.');
        $this->assertSame($proven->address_confirmed_at->format('Y-m-d\\TH:i:s'), substr((string) $first->json('confirmedAt'), 0, 19));
        $this->assertTrue($reader->listConfirmed($person, $this->at(10))[0]->addressProven ?? false);
        $this->callOperationFromRead('POST', $path, null, $token)->assertStatus(200)->assertJsonPath('confirmedAt', $first->json('confirmedAt'));
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$this->registrations->byAdmin($this->twoPriceClass(), $this->people->person(), $this->people->person())->public_id.'/confirmAddress', null, $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertTrue($this->app->make(RegistrationNotices::class)->send(RegistrationNotices::REGISTERED, $registration->public_id, 'again'));
        $this->assertSame('', $this->sentOf(RegistrationNotices::REGISTERED, $registration->public_id)->secrets[RegistrationNotices::CONFIRM] ?? null, 'Once proven, a confirmation sent again carries no button.');
    }

    public function test_a_new_pass_goes_to_the_address_the_confirmation_went_to_and_the_old_one_stops(): void
    {
        $log = $this->recordedLog();
        [$registration, $email] = $this->bought();
        [$old] = $this->passesOf($registration);
        [, $asAdmin] = $this->signedIn([Permission::EventsRegistrationReissuePass, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->travel(5)->minutes();

        $ordered = $this->callOperationFromRead('POST', $this->passesPath($registration), [], [...$asAdmin, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value]);

        $ordered->assertStatus(202)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $registration->public_id);
        $this->assertRespondsAsDeclared($ordered);
        $this->assertNotNull($ordered->json('passIssuedAt'), 'The pass sent before works until the new one is issued.');
        $this->assertNull($this->passesOf($registration)[0]->replaced_at);
        $this->assertCount(1, $this->runJobs(SendNewSessionPass::class, $registration->public_id));

        $sent = $this->notifier->to(SessionPassNotices::REISSUED, $email);
        $this->assertCount(1, $sent, 'The new pass goes to the address the confirmation went to.');
        $this->assertNull($sent[0]->recipient->person, 'To that address alone, as the confirmation went.');
        [, $text] = $this->passIn($sent[0]->secrets[SessionPassSentences::PARAMETER] ?? '');
        $passes = $this->passesOf($registration);
        $this->assertCount(2, $passes);
        $this->assertSame($old->id, $passes[0]->id);
        $this->assertNotNull($passes[0]->replaced_at, 'The old pass stops.');
        $this->assertSame(hash('sha256', $text), $passes[1]->fingerprint);
        $this->assertNull($passes[1]->replaced_at);
        $this->assertEquals($passes[1]->issued_at, $this->readOf($registration)->passIssuedAt, 'The registration says when the pass that works was issued.');
        $this->assertFalse(TableText::anyHolds(['session_passes', 'jobs', 'failed_jobs', 'audit_entries', 'messages', 'idempotency_keys'], $text), 'The new pass is in no record, job, audit entry or kept answer.');
        $this->assertStringNotContainsString($text, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        $this->assertContains('Session pass replaced', $log->messages('info'));
    }

    public function test_a_new_pass_sent_again_replaces_nothing_more_and_a_repeat_of_the_call_orders_it_once(): void
    {
        [$registration] = $this->bought();
        [, $asAdmin] = $this->signedIn([Permission::EventsRegistrationReissuePass, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $headers = [...$asAdmin, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value];

        $first = $this->callOperationFromRead('POST', $this->passesPath($registration), [], $headers)->assertStatus(202);
        $this->callOperationFromRead('POST', $this->passesPath($registration), [], $headers)->assertStatus(202)->assertExactJson((array) $first->json());

        $jobs = $this->runJobs(SendNewSessionPass::class, $registration->public_id);
        $this->assertCount(1, $jobs, 'A repeat with the same key orders nothing more.');
        $this->runAgain($jobs[0]);
        $passes = $this->passesOf($registration);
        $this->assertCount(3, $passes);
        $this->assertNotNull($passes[0]->replaced_at);
        $this->assertSame([null, null], [$passes[1]->replaced_at, $passes[2]->replaced_at], 'A send tried again stops no pass it sent.');
    }

    public function test_a_person_sends_their_own_and_another_persons_registration_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $mine = $this->registrations->registered($this->twoPriceClass(0, 0, 0), $person)->registrations[0];
        $theirs = $this->registrations->byAdmin($this->twoPriceClass(0, 0, 0), $this->people->person(), $this->people->person());
        $this->runJobs(SendRegistrationNotice::class, $mine->public_id);
        $this->runJobs(SendRegistrationNotice::class, $theirs->public_id);
        [, $as] = $this->signedIn(person: $person);
        $key = fn (): array => ['Idempotency-Key' => 'pass-'.$this->unknownId()->value];

        $unknown = $this->callOperationFromRead('POST', '/api/v1/registrations/'.$this->unknownId()->value.'/reissuePass', [], [...$as, ...$key()])->assertStatus(403);
        $this->callOperationFromRead('POST', $this->passesPath($theirs), [], [...$as, ...$key()])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error', $unknown->json('error'));
        $this->callOperationFromRead('POST', $this->passesPath($mine), ['address' => 'other@example.org'], [...$as, ...$key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['address']]]);
        [, $noRole] = $this->signedIn([Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRosterView]);
        $this->callOperationFromRead('POST', $this->passesPath($mine), [], [...$noRole, ...$key()])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->jobsOf(SendNewSessionPass::class, $mine->public_id) + $this->jobsOf(SendNewSessionPass::class, $theirs->public_id));

        $this->callOperationFromRead('POST', $this->passesPath($mine), [], [...$as, ...$key()])->assertStatus(202);
        $this->runJobs(SendNewSessionPass::class, $mine->public_id);
        $sent = $this->sentOf(SessionPassNotices::REISSUED, null);
        $this->assertSame($person->id, $sent->recipient->person?->id, 'A seat registered signed in is told as its confirmation was, to the person.');
        $this->assertCount(1, array_filter($this->passesOf($mine), static fn (SessionPass $pass): bool => $pass->replaced_at === null));
    }

    public function test_a_pass_the_worker_issues_after_the_page_was_drawn_leaves_the_registrations_tag_so_a_cancel_from_it_goes_through(): void
    {
        $person = $this->people->withSignIn();
        $registration = $this->registrations->registered($this->twoPriceClass(0, 0, 0), $person)->registrations[0];
        [, $as] = $this->signedIn(person: $person);
        $path = '/api/v1/registrations/'.$registration->public_id;
        $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('passIssuedAt', null);
        $tag = (string) $read->headers->get(EntityTagHeader::HEADER);

        $this->assertCount(1, $this->runJobs(SendRegistrationNotice::class, $registration->public_id));
        $this->assertCount(1, $this->passesOf($registration), 'The worker issued the pass after the read.');

        $this->callOperation('POST', $path.'/cancel', [], [...$as, RequireIfMatch::HEADER => $tag, 'Idempotency-Key' => 'cancel-'.$this->unknownId()->value])->assertStatus(200);
    }

    public function test_each_new_pass_is_counted_against_the_mail_to_its_address(): void
    {
        [$registration] = $this->bought();
        [, $asAdmin] = $this->signedIn([Permission::EventsRegistrationReissuePass, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        // Buying the seat counted one mail to the address typed, and each new pass counts one more.
        $this->settings->set(RateLimitSettings::TYPED_ADDRESS_PER_TARGET, 2);

        $this->callOperationFromRead('POST', $this->passesPath($registration), [], [...$asAdmin, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value])->assertStatus(202);
        $over = $this->callOperationFromRead('POST', $this->passesPath($registration), [], [...$asAdmin, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value]);

        $over->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(1, $this->jobsOf(SendNewSessionPass::class, $registration->public_id));
    }

    public function test_a_wording_that_leaves_the_pass_the_button_and_what_is_still_to_sign_out_still_carries_them(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesNotificationEdit]);

        $previewed = $this->callOperationFromRead('POST', '/api/v1/notifications/'.RegistrationNotices::REGISTERED.'/preview', ['version' => 'long', 'longVersion' => ['subject' => 'Registered', 'body' => 'Hello {name}. See you at {event}.']], $as);

        $previewed->assertStatus(200);
        $this->assertSame('Hello Sample Person. See you at Sample class. '.SessionPassSentences::SAMPLE.' '.RegistrationNotices::CONFIRM_WORDS.' '.self::FRONTEND.RegistrationLinks::CONFIRM_ADDRESS_PATH.'?secret=sample '."\n\n".RegistrationNotices::TO_SIGN_SAMPLE, $previewed->json('body'), 'And the button that proves the address, and what is still to sign in a paragraph of its own.');
    }

    public function test_the_roster_answers_when_a_nonmembers_pass_was_issued_as_the_registrations_read_does(): void
    {
        [$registration] = $this->bought();

        $row = $this->rosterRowOf($registration);

        $this->assertArrayHasKey('passIssuedAt', $row);
        $this->assertNotNull($row['passIssuedAt']);
        $read = $this->readOf($registration)->passIssuedAt;
        $this->assertInstanceOf(\DateTimeInterface::class, $read);
        $this->assertSame($read->getTimestamp(), CarbonImmutable::parse((string) $row['passIssuedAt'])->getTimestamp(), 'The registrant and the registration\'s read agree.');
    }

    public function test_the_roster_answers_null_for_a_members_seat(): void
    {
        $registration = $this->registrations->registered($this->membersClass(price: 0), $this->member())->registrations[0];
        $this->runJobs(SendRegistrationNotice::class, $registration->public_id);

        $row = $this->rosterRowOf($registration);

        $this->assertArrayHasKey('passIssuedAt', $row, 'Given, as null.');
        $this->assertNull($row['passIssuedAt']);
    }

    public function test_after_a_new_pass_is_sent_the_roster_answers_its_issue_time(): void
    {
        [$registration] = $this->bought();
        $before = (string) $this->rosterRowOf($registration)['passIssuedAt'];
        [, $asAdmin] = $this->signedIn([Permission::EventsRegistrationReissuePass, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $this->travel(5)->minutes();
        $this->callOperationFromRead('POST', $this->passesPath($registration), [], [...$asAdmin, 'Idempotency-Key' => 'pass-'.$this->unknownId()->value])->assertStatus(202);
        $this->runJobs(SendNewSessionPass::class, $registration->public_id);

        $after = $this->rosterRowOf($registration)['passIssuedAt'];

        $newest = $this->passesOf($registration)[1]->issued_at;
        $this->assertInstanceOf(\DateTimeInterface::class, $newest);
        $this->assertSame($newest->getTimestamp(), CarbonImmutable::parse((string) $after)->getTimestamp(), 'The new pass\'s time.');
        $this->assertGreaterThan(CarbonImmutable::parse($before)->getTimestamp(), CarbonImmutable::parse((string) $after)->getTimestamp());
    }

    #[Group('slow')]
    public function test_a_page_of_registrants_reads_their_passes_in_the_same_statements_however_many_it_lists(): void
    {
        $resources = $this->app->make(RegistrationResources::class);
        $few = $this->seatsWithPasses(5);
        $many = $this->seatsWithPasses(50);
        $resources->registrants($few[0], $few[1]);
        $resources->registrants($many[0], $many[1]);

        [$fewStatements, $fewPasses] = $this->statementsOf(static fn (): mixed => $resources->registrants($few[0], $few[1]));
        [$manyStatements, $manyPasses] = $this->statementsOf(static fn (): mixed => $resources->registrants($many[0], $many[1]));

        $this->assertSame($fewStatements, $manyStatements, 'A page of fifty costs what a page of five does.');
        $this->assertSame($fewPasses, $manyPasses, 'The passes of fifty are read in the statements of five.');
        $this->assertCount(25, array_filter($resources->registrants($many[0], $many[1]), static fn (mixed $row): bool => $row->passIssuedAt !== null));
    }

    /**
     * A row of a session's roster as an admin who reads it whole is answered it.
     *
     * @param  Registration  $registration  The registration.
     * @return array<array-key, mixed>
     */
    private function rosterRowOf(Registration $registration): array
    {
        [, $as] = $this->signedIn([Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $session = $this->stored(Session::class)->whereKey($registration->session_id)->value('public_id');
        foreach ((array) $this->callOperation('GET', '/api/v1/sessions/'.$session.'/registrations', headers: $as)->assertStatus(200)->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $registration->public_id) {
                return $item;
            }
        }

        throw new \LogicException('The registration is on its roster.');
    }

    /**
     * A class with seats registered by an admin for nonmembers, every other one given a pass.
     *
     * @param  int  $count  How many seats.
     * @return array{0: Session, 1: list<Registration>}
     */
    private function seatsWithPasses(int $count): array
    {
        $session = $this->openClass(seats: $count, nonmember: 0, member: 0);
        $admin = $this->people->person();
        $passes = $this->app->make(SessionPasses::class);
        $registrations = [];
        for ($index = 0; $index < $count; $index++) {
            $registration = $this->registrations->byAdmin($session, $this->people->person(), $admin);
            if ($index % 2 === 0) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sessionPass'), static fn (): string => $passes->issue($registration)->fingerprint());
            }
            $registrations[] = $registration;
        }

        return [$session, $registrations];
    }

    /**
     * How many statements a piece of work ran, and how many of them read the session passes.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return array{0: int, 1: int}
     */
    private function statementsOf(\Closure $work): array
    {
        $count = 0;
        $passes = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count, &$passes): void {
            $count++;
            $passes += str_contains($query->sql, 'session_passes') ? 1 : 0;
        });
        $work();

        return [$count, $passes];
    }

    /**
     * One seat or more bought by a nonmember nobody signed in, for a free class for anyone, completed and
     * its confirmation sent.
     *
     * @param  array<string, mixed>  $more  More of the body.
     * @param  int  $seats  How many registrations it makes.
     * @return array{0: Registration, 1: string} The first registration, and the address typed.
     */
    private function bought(array $more = [], int $seats = 1): array
    {
        $body = $this->nonmember($more);
        $started = $this->buy($this->openClass(seats: 5, nonmember: 0, member: 0), $body)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        $this->assertSame(1, $this->runConfirmations($id));
        $registrations = array_values($this->stored(Registration::class)->where('purchase_id', $this->purchase($id)->id)->orderBy('id')->get()->all());
        $this->assertCount($seats, $registrations);

        return [$registrations[0], (string) $body['email']];
    }

    /**
     * The session and the pass a sentence's link carries.
     *
     * @param  string  $sentence  The sentence.
     * @return array{0: string, 1: string}
     */
    private function passIn(string $sentence): array
    {
        $this->assertSame(1, preg_match(self::PASS_PATTERN, $sentence, $found), 'The sentence carries the link of the pass.');

        return [$found[1] ?? '', $found[2] ?? ''];
    }

    /**
     * A registration's passes, the first issued first.
     *
     * @param  Registration  $registration  The registration.
     * @return list<SessionPass>
     */
    private function passesOf(Registration $registration): array
    {
        return array_values($this->stored(SessionPass::class)->where('registration_id', $registration->id)->orderBy('id')->get()->all());
    }

    /**
     * A registration as its read answers it.
     *
     * @param  Registration  $registration  The registration.
     */
    private function readOf(Registration $registration): RegistrationResource
    {
        return $this->app->make(RegistrationResources::class)->registrations([$registration])[0];
    }

    /**
     * The path of the operation that sends a new pass.
     *
     * @param  Registration  $registration  The registration.
     */
    private function passesPath(Registration $registration): string
    {
        return '/api/v1/registrations/'.$registration->public_id.'/reissuePass';
    }

    /**
     * The last notice of a key handed to the notifier, about a registration where one is named.
     *
     * @param  string  $key  The notice's key.
     * @param  ?string  $registrationId  The registration its origin names; null for any.
     */
    private function sentOf(string $key, ?string $registrationId): NotificationTarget
    {
        $found = null;
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && ($registrationId === null || str_contains($sent['origin'], $registrationId))) {
                $found = $sent['target'];
            }
        }

        return $found ?? throw new \LogicException("No notice {$key} was handed over.");
    }

    /**
     * Run each job of a class waiting on the queue whose payload names a value, as a worker would, and take
     * it off the queue.
     *
     * @param  class-string  $class  The job's class.
     * @param  string  $names  A value its payload holds.
     * @return list<object> The jobs run.
     */
    private function runJobs(string $class, string $names): array
    {
        $run = [];
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$names.'%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [$class]]) : null;
            if (! $job instanceof $class) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->runAgain($job);
            $run[] = $job;
        }

        return $run;
    }

    /**
     * Run a job as the worker does, as one tried again is run.
     *
     * @param  object  $job  The job.
     */
    private function runAgain(object $job): void
    {
        if (method_exists($job, 'setJob')) {
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
        }
        $handle = [$job, 'handle'];
        $this->assertIsCallable($handle);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sessionPass'), function () use ($handle): bool {
            $this->app->call($handle);

            return true;
        });
    }

    /**
     * How many jobs of a class wait on the queue naming a value.
     *
     * @param  class-string  $class  The job's class.
     * @param  string  $names  A value its payload holds.
     */
    private function jobsOf(string $class, string $names): int
    {
        $count = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%'.$names.'%')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $count += is_string($command) && unserialize($command, ['allowed_classes' => [$class]]) instanceof $class ? 1 : 0;
        }

        return $count;
    }
}
