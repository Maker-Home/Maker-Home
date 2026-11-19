<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Access\CredentialResolvers;
use App\Services\Access\CredentialScan;
use App\Services\Badges\BadgeEnrollments;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Registrations\ClassPasses;
use App\Support\Access\ScannedCredential;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\StartingRoles;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\Access\FakeCredentialResolver;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * Finding a person by a scan of their badge at the onboarding desk (docs/design.md MEM-22, ACC-5, ACC-28,
 * SEC-10, SEC-28), with a real badge code, signed as a phone signs one: a holder of Membership, of
 * Employee and of the System admin is answered the person as a row of the list of people shows them, never
 * with the fields their own read alone gives, and the answer is not stored; a suspended person is answered
 * and said to be suspended; a merged person's badge is nobody's; a key that may list people is answered
 * and its codes that belong to nobody are counted under the cap; a member without
 * the permission and a personal token are refused; the same code shown again is used already; an expired
 * code, a revoked phone and a text that is no code are refused with their reasons, and a class pass and an
 * access card's number as codes that belong to nobody; past the cap every scan is refused before the code
 * is looked at, and a code of another type is counted toward it; nothing but the code's one use is written,
 * and the notice of a new phone is still owed to a reader; and nothing of what was scanned is in any
 * table, log line or answer.
 */
final class IdentifyPersonTest extends AttendanceTestCase
{
    /** The operation's path. */
    private const string PATH = '/api/v1/people/identifications';

    /** The fields of a person that their own read alone gives, and a row of a list never does. */
    private const array READ_ALONE = ['nameFields', 'profileFields', 'adminFields', 'household', 'memberships', 'roles', 'noShowWarning', 'balance'];

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_holder_of_membership_of_employee_and_of_the_system_admin_is_answered_the_person(): void
    {
        foreach ([StartingRoles::MEMBERSHIP, 'Employee', StartingRoles::SYSTEM_ADMIN] as $role) {
            $person = $this->member(null);
            $answer = $this->identify($this->codeOf($this->phoneOf($person), $person), $this->holding($role));
            $answer->assertStatus(200);

            $answer->assertJsonPath('id', $person->public_id)->assertJsonPath('displayName', $person->display_name);
            $this->assertSame('no-store', $answer->headers->get('Cache-Control'), "The answer to {$role} is not stored.");
        }
    }

    public function test_the_answer_is_the_row_a_list_shows_and_holds_no_field_the_persons_own_read_alone_gives(): void
    {
        $person = $this->member(null);
        $as = $this->holding(StartingRoles::SYSTEM_ADMIN);
        $whole = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
        foreach (['memberships', 'roles', 'balance', 'household'] as $field) {
            $this->assertArrayHasKey($field, (array) $whole->json(), "The person's own read gives {$field} to this caller.");
        }

        $answer = $this->identify($this->codeOf($this->phoneOf($person), $person), $as)->assertStatus(200);

        $answer->assertJsonPath('id', $person->public_id)->assertJsonPath('legalName', $person->legal_name);
        foreach (self::READ_ALONE as $field) {
            $this->assertArrayNotHasKey($field, (array) $answer->json(), "A row holds no {$field}.");
        }
    }

    public function test_a_suspended_persons_badge_answers_the_person_said_to_be_suspended(): void
    {
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        $this->assertInstanceOf(Suspension::class, $this->app->make(Suspensions::class)->suspend($person, 'Left a machine running.', $this->people->person()));

        $this->identify($this->codeOf($phone, $person), $this->holding(StartingRoles::MEMBERSHIP))->assertStatus(200)
            ->assertJsonPath('id', $person->public_id)->assertJsonPath('suspended', true);
    }

    public function test_a_merged_persons_badge_is_nobodys_and_is_counted_as_a_code_that_belongs_to_nobody(): void
    {
        $this->settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 1);
        $kept = $this->member(null);
        $merged = $this->member(null);
        $phone = $this->phoneOf($merged);
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));
        $as = $this->holding(StartingRoles::MEMBERSHIP);

        $answer = $this->refused($this->identify($this->codeOf($phone, $merged), $as), 'credentialUnknown', 'This code is not known. Ask them to open their badge and show it again, or find them by name.');

        $this->assertStringNotContainsString($kept->public_id, (string) $answer->getContent());
        $this->identify('guess one', $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_key_that_may_list_people_is_answered_and_its_codes_that_belong_to_nobody_are_counted_under_the_cap(): void
    {
        $this->settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 1);
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        [$maker] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::MembersPersonList, Permission::MembersPersonView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Desk key '.$this->unknownId()->value, [Permission::MembersPersonList, Permission::MembersPersonView], null, null, $maker->publicId()));
        $key = ['MH-Integration-Key' => $made->text->text()];

        $this->identify($this->codeOf($phone, $person, 2), $key)->assertStatus(200)->assertJsonPath('id', $person->public_id);
        $this->identify('guess one', $key)->assertStatus(422)->assertJsonPath('error.reason', 'credentialUnknown');
        $this->identify($this->codeOf($phone, $person), $key)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->identify($this->codeOf($phone, $person), $this->holding(StartingRoles::MEMBERSHIP))->assertStatus(200);
    }

    public function test_a_member_without_the_permission_and_a_personal_token_are_refused_before_the_code_is_used(): void
    {
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person);
        [, $member] = $this->signedIn();
        [, $personal] = $this->signedIn([Permission::MembersPersonList], TokenScope::PersonalToken);

        $this->identify($code, $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->identify($code, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');

        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not used.');
        $this->identify($code, $this->holding(StartingRoles::MEMBERSHIP))->assertStatus(200)->assertJsonPath('id', $person->public_id);
    }

    public function test_the_same_code_again_an_expired_code_a_revoked_phone_and_a_text_that_is_no_code_are_refused_with_their_reasons(): void
    {
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        $code = $this->codeOf($phone, $person, 2);
        $revoked = $this->member(null);
        $old = $this->phoneOf($revoked);
        $this->app->make(BadgeEnrollments::class)->revoke($old['enrollment']);
        $as = $this->holding(StartingRoles::MEMBERSHIP);

        $this->identify($code, $as)->assertStatus(200)->assertJsonPath('id', $person->public_id);
        $answers = [
            $this->refused($this->identify($code, $as), 'badgeReplayed', 'This badge code was used already. Ask them to show the new code on their badge.'),
            $this->refused($this->identify($this->codeOf($phone, $person, 16), $as), 'badgeExpired', 'This badge code has run out. Ask them to open their badge again.'),
            $this->refused($this->identify($this->codeOf($old, $revoked), $as), 'enrollmentRevoked', 'This badge is from a phone that is no longer set up. Find them by name.'),
            $this->refused($this->identify('not a code at all', $as), 'credentialUnknown', 'This code is not known. Ask them to open their badge and show it again, or find them by name.'),
        ];

        foreach ($answers as $answer) {
            foreach ([$person, $revoked] as $named) {
                $this->assertStringNotContainsString($named->display_name, (string) $answer->getContent(), 'A refusal names nobody.');
                $this->assertStringNotContainsString($named->public_id, (string) $answer->getContent());
            }
        }
    }

    public function test_a_class_pass_and_an_access_cards_number_are_codes_that_belong_to_nobody_and_are_counted_toward_the_cap(): void
    {
        $this->settings->set(RateLimitSettings::unknownCodesPerHour(RateLimitClass::CheckIn), 2);
        $person = $this->member(null);
        $card = new FakeCredentialResolver(AccessCredentialType::AccessCard);
        $card->holds('a card number', $person->publicId());
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::AccessCard, static fn (): CredentialResolver => $card);
        $guest = $this->registrations->registered($this->eventWithAgeLines([], $this->at(3)), $this->people->person(name: 'Sample Guest One'))->registrations[0];
        $pass = $this->app->make(ClassPasses::class)->issue($guest)->text();
        $phone = $this->phoneOf($person);
        $as = $this->holding(StartingRoles::MEMBERSHIP);

        $this->refused($this->identify($pass, $as), 'credentialUnknown', 'This code is not known. Ask them to open their badge and show it again, or find them by name.');
        $this->refused($this->identify('a card number', $as), 'credentialUnknown', 'This code is not known. Ask them to open their badge and show it again, or find them by name.');
        $paused = $this->identify($this->codeOf($phone, $person), $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit')
            ->assertJsonPath('error.message', 'Scanning is paused for a while, since too many codes scanned were not known. Find the person by name.');

        $this->assertGreaterThan(0, (int) $paused->headers->get('Retry-After'), 'The refusal says how long to wait.');
        $this->assertSame(0, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code was not looked at.');
    }

    public function test_nothing_but_the_codes_one_use_is_written_and_the_notice_of_a_new_phone_is_still_owed_to_a_reader(): void
    {
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        $as = $this->holding(StartingRoles::MEMBERSHIP);
        $records = DB::table('access_records')->count();
        $checkIns = DB::table('event_check_ins')->count();
        $audit = DB::table('audit_entries')->count();

        $this->identify($this->codeOf($phone, $person, 2), $as)->assertStatus(200);

        $this->assertSame(1, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count(), 'The code is used once.');
        $this->assertSame([$records, $checkIns, $audit], [DB::table('access_records')->count(), DB::table('event_check_ins')->count(), DB::table('audit_entries')->count()], 'No access record, check-in or audit entry is written.');
        $atReader = DB::transaction(fn (): ScannedCredential => $this->app->make(CredentialScan::class)->scan($this->codeOf($phone, $person, 1), now()->toDateTimeImmutable()));
        $this->assertSame([null, AccessNotice::NewPhoneEnrolled], [$atReader->refusal, $atReader->notice]);
    }

    public function test_nothing_of_what_was_scanned_is_in_any_table_log_line_or_answer(): void
    {
        $person = $this->member(null);
        $phone = $this->phoneOf($person);
        $badge = $this->codeOf($phone, $person, 2);
        $expired = $this->codeOf($phone, $person, 16);
        $unknown = 'mhp_'.bin2hex(random_bytes(16));
        $as = $this->holding(StartingRoles::MEMBERSHIP);

        $answers = [];
        $statuses = [];
        foreach ([$badge, $badge, $expired, $unknown] as $text) {
            $answer = $this->identify($text, $as);
            $answers[] = (string) $answer->getContent();
            $statuses[] = $answer->getStatusCode().' '.($answer->json('error.reason') ?? '');
        }

        $this->assertSame(['200 ', '422 badgeReplayed', '422 badgeExpired', '422 credentialUnknown'], $statuses, 'Every answer the operation gives is searched.');
        $lines = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Scan refused at identifying a person'));
        $this->assertSame(['code' => 'credentialNotAccepted', 'reason' => 'credentialUnknown'], $lines[2]['context'] ?? null, 'A refused scan is logged by its code and reason.');
        $logged = json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        /** @var list<string> $tables */
        $tables = DB::table('information_schema.tables')->where('table_schema', DB::raw('current_schema()'))->where('table_type', 'BASE TABLE')->orderBy('table_name')->pluck('table_name')->all();
        $this->assertContains('jobs', $tables);
        foreach ([$badge, $expired, $unknown] as $text) {
            $this->assertStringNotContainsString($text, $logged, 'No log line holds it.');
            foreach ($answers as $answer) {
                $this->assertStringNotContainsString($text, $answer, 'No answer holds it.');
            }
            foreach ($tables as $table) {
                $this->assertFalse(TableText::anyHolds([$table], $text), "Nothing in {$table} holds it.");
            }
        }
    }

    /**
     * Scan a code at the onboarding desk, as a caller.
     *
     * @param  string  $code  What was scanned.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function identify(string $code, array $as): TestResponse
    {
        return $this->callOperation('POST', self::PATH, ['code' => $code], $as);
    }

    /**
     * Hold that a scan was refused as a code not accepted, with its reason and words.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @param  string  $reason  The reason it carries.
     * @param  string  $words  What the admin is told.
     * @return TestResponse<Response>
     */
    private function refused(TestResponse $answer, string $reason, string $words): TestResponse
    {
        return $answer->assertStatus(422)->assertJsonPath('error.code', 'credentialNotAccepted')->assertJsonPath('error.reason', $reason)->assertJsonPath('error.message', $words);
    }

    /**
     * The headers of a new person signed in who holds one of the starting roles, with a second factor
     * just proven.
     *
     * @param  string  $name  The starting role's name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, null));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * A phone enrolled for a person's badge, through the badges part's own service.
     *
     * @param  Person  $person  Whose it is.
     * @return array{key: PhoneKey, enrollment: BadgeEnrollment}
     */
    private function phoneOf(Person $person): array
    {
        $key = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $key->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return ['key' => $key, 'enrollment' => $enrollment];
    }

    /**
     * A badge's code a phone made some seconds before now, as it shows it.
     *
     * @param  array{key: PhoneKey, enrollment: BadgeEnrollment}  $phone  The phone.
     * @param  Person  $person  Whose badge it is.
     * @param  int  $secondsAgo  How long ago it was made.
     */
    private function codeOf(array $phone, Person $person, int $secondsAgo = 1): string
    {
        return $phone['key']->code($person->public_id, $phone['enrollment']->public_id, now()->getTimestamp() - $secondsAgo);
    }
}
