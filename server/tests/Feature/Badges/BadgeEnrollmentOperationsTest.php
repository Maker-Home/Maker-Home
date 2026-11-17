<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Contracts\CallerIdentifier;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\Badges\BadgeEnrollment;
use App\Services\Badges\BadgeEnrollments;
use App\Support\Api\Caller;
use App\Support\Badges\BadgeSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Badges\PhoneKey;

/**
 * The operations of the badge's enrollments (docs/design.md ACC-5, ACC-18, ACC-26, ACC-28, POR-5, NTF-9,
 * AUD-3, SEC-10, PRM-14): a member enrolls their own phone from a sign-in session, with no
 * reauthentication, and is told on every channel; a repeat with the same idempotency key answers the
 * first; a key enrolled once and a person past the limit are refused; nobody else enrolls for them, and no
 * role, key, personal token, link or hand-over reaches enrolling. A person lists their own phones, the
 * newest first and never a key, and an admin lists anyone's; a person revokes their own, and an admin
 * revokes another's behind a recent reauthentication. A person the caller may not see is answered as an id
 * that names nobody.
 */
final class BadgeEnrollmentOperationsTest extends BadgesTestCase
{
    public function test_a_member_enrolls_their_own_phone_and_is_told_and_the_trail_says_who(): void
    {
        $member = $this->callers->signedIn($this->states->inGoodStanding());
        $person = $member['person'];
        $key = PhoneKey::make();

        $response = $this->callOperation('POST', $this->enrollmentsOf($person), ['publicKey' => $key->publicKey()], $member['headers']);

        $response->assertStatus(201)->assertJsonPath('name', 'Phone')->assertJsonPath('lastUsedAt', null)->assertJsonPath('revokedAt', null);
        $this->assertSame(['id', 'name', 'createdAt', 'lastUsedAt', 'revokedAt'], array_keys((array) $response->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($key->publicKey(), (string) $response->getContent(), 'The answer never holds the key.');
        $stored = $this->stored(BadgeEnrollment::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, 'Phone', $key->publicKey(), null], [$stored->person_id, $stored->name, $stored->public_key, $stored->revoked_at]);
        $this->assertSame([['personId' => $person->public_id, 'badgeEnrollmentId' => $stored->public_id]], $this->announced(HookName::BadgeEnrollmentCreated));
        $entry = DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$person->public_id, 'enrollBadge', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
        $this->callOperation('POST', $this->enrollmentsOf($person), ['publicKey' => PhoneKey::make()->publicKey(), 'name' => 'Sample phone two'], $member['headers'])
            ->assertStatus(201)->assertJsonPath('name', 'Sample phone two');
    }

    public function test_a_repeat_with_the_same_idempotency_key_answers_the_first_and_enrolls_once(): void
    {
        $member = $this->callers->signedIn();
        $body = ['publicKey' => PhoneKey::make()->publicKey(), 'name' => 'Sample phone'];
        $headers = [...$member['headers'], 'Idempotency-Key' => 'sample-enroll-'.$this->ids->next()->value];

        $first = $this->callOperation('POST', $this->enrollmentsOf($member['person']), $body, $headers);
        $second = $this->callOperation('POST', $this->enrollmentsOf($member['person']), $body, $headers);
        $withoutKey = $this->callOperation('POST', $this->enrollmentsOf($member['person']), $body, $member['headers']);

        $first->assertStatus(201);
        $this->assertSame([201, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $withoutKey->assertStatus(409)->assertJsonPath('error.code', 'publicKeyTaken');
        $this->assertSame(1, $this->stored(BadgeEnrollment::class)->where('person_id', $member['person']->id)->count());
        $this->assertCount(1, $this->announced(HookName::BadgeEnrollmentCreated));
    }

    public function test_a_key_enrolled_once_is_never_enrolled_again_for_anyone(): void
    {
        $owner = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $key = PhoneKey::make()->publicKey();
        $made = $this->callOperation('POST', $this->enrollmentsOf($owner['person']), ['publicKey' => $key], $owner['headers'])->assertStatus(201);
        $this->callOperation('DELETE', $this->enrollmentsOf($owner['person']).'/'.$made->json('id'), headers: $owner['headers'])->assertStatus(200);

        foreach ([$owner, $other] as $who) {
            $this->callOperation('POST', $this->enrollmentsOf($who['person']), ['publicKey' => $key], $who['headers'])
                ->assertStatus(409)->assertJsonPath('error.code', 'publicKeyTaken');
        }
        $this->assertSame(0, $this->stored(BadgeEnrollment::class)->where('person_id', $other['person']->id)->count());
    }

    public function test_past_the_limit_a_phone_is_refused_until_one_is_revoked(): void
    {
        $this->settings->set(BadgeSettings::ENROLLMENT_LIMIT, 2);
        $member = $this->callers->signedIn();
        $path = $this->enrollmentsOf($member['person']);
        $firstId = (string) $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey()], $member['headers'])->assertStatus(201)->json('id');
        $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey()], $member['headers'])->assertStatus(201);

        $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey()], $member['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'badgeEnrollmentLimitReached')->assertJsonPath('error.message', 'You have 2 phones set up for your badge, which is the most allowed. Revoke one first.');
        $this->callOperation('DELETE', $path.'/'.$firstId, headers: $member['headers'])->assertStatus(200);
        $this->callOperation('POST', $path, ['publicKey' => PhoneKey::make()->publicKey()], $member['headers'])->assertStatus(201);
        $this->assertSame(3, $this->stored(BadgeEnrollment::class)->where('person_id', $member['person']->id)->count());
    }

    public function test_nobody_enrolls_for_another_person_and_no_key_personal_token_link_or_hand_over_enrolls_at_all(): void
    {
        $member = $this->callers->signedIn();
        $person = $member['person'];
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage, Area::Members->value => Level::Manage]);
        $key = $this->makeKey($admin['headers'], ['access.check.start']);
        $personal = $this->callers->withPersonalToken($person);
        $body = ['publicKey' => PhoneKey::make()->publicKey()];

        // Enrolling is the person's own alone, so another person, an admin of every area included, is
        // answered as for a record that is not theirs.
        $this->callOperation('POST', $this->enrollmentsOf($person), $body, $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $this->enrollmentsOf($admin['person']), $body, $member['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $this->enrollmentsOf($person), $body, $key['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.badgeEnrollment.enroll');
        $this->callOperation('POST', $this->enrollmentsOf($person), $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', $this->enrollmentsOf($person), $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $callers = new ScriptedCallerIdentifier;
        foreach ([TokenScope::HandOver, TokenScope::PayLink] as $scope) {
            $callers->accept($scope->value, new Caller(CredentialType::Token, $person->publicId(), $this->ids->next(), [$scope]));
        }
        $this->app->instance(CallerIdentifier::class, $callers);
        foreach ([TokenScope::HandOver, TokenScope::PayLink] as $scope) {
            $this->callOperation('POST', $this->enrollmentsOf($person), $body, ['Authorization' => 'Bearer '.$scope->value])
                ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->assertSame(0, $this->stored(BadgeEnrollment::class)->whereIn('person_id', [$person->id, $admin['person']->id])->count());
        $this->assertSame([], $this->announced(HookName::BadgeEnrollmentCreated));
    }

    public function test_the_list_holds_every_phone_the_newest_first_with_its_last_use_and_never_a_key(): void
    {
        $reader = $this->reader();
        $member = $this->callers->signedIn($this->states->inGoodStanding());
        $person = $member['person'];
        $older = $this->phoneOf($person);
        $newer = $this->phoneOf($person);
        $this->phoneOf($this->people->person());
        $this->app->make(BadgeEnrollments::class)->revoke($older['enrollment']);
        $this->check($this->codeOfPhone($newer, $person), $reader)->assertJsonPath('allowed', true);

        $first = $this->callOperation('GET', $this->enrollmentsOf($person).'?limit=1', headers: $member['headers']);
        $next = $this->callOperation('GET', $this->enrollmentsOf($person).'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $member['headers']);

        $first->assertStatus(200)->assertJsonPath('items.0.id', $newer['enrollment']->public_id)->assertJsonPath('items.0.revokedAt', null);
        $this->assertNotNull($first->json('items.0.lastUsedAt'));
        $next->assertStatus(200)->assertJsonPath('items.0.id', $older['enrollment']->public_id)->assertJsonPath('items.0.lastUsedAt', null)->assertJsonPath('nextCursor', null);
        $this->assertNotNull($next->json('items.0.revokedAt'));
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        foreach ([$first, $next] as $page) {
            $this->assertStringNotContainsString($older['key']->publicKey(), (string) $page->getContent());
            $this->assertStringNotContainsString($newer['key']->publicKey(), (string) $page->getContent());
        }
    }

    public function test_an_admin_lists_anyones_phones_and_a_member_another_persons_is_answered_as_nobodys(): void
    {
        $person = $this->people->person(name: 'Sample Hidden Person');
        $phone = $this->phoneOf($person);
        $admin = $this->admin([Area::Access->value => Level::View, Area::Members->value => Level::View]);
        $member = $this->callers->signedIn();

        $this->callOperation('GET', $this->enrollmentsOf($person), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.id', $phone['enrollment']->public_id);
        $toHidden = $this->callOperation('GET', $this->enrollmentsOf($person), headers: $member['headers']);
        $toNobody = $this->callOperation('GET', $this->enrollmentsOf($this->ids->next()->value), headers: $member['headers']);

        $toNobody->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame([$toNobody->getStatusCode(), $toNobody->getContent()], [$toHidden->getStatusCode(), $toHidden->getContent()]);
        $this->assertStringNotContainsString('Sample Hidden Person', (string) $toHidden->getContent());
    }

    public function test_a_member_revokes_their_own_phone_for_good_and_a_second_revoke_answers_as_the_first(): void
    {
        $reader = $this->reader();
        $member = $this->callers->signedIn($this->states->inGoodStanding());
        $phone = $this->phoneOf($member['person']);
        $this->reauthentications(false);
        $path = $this->enrollmentsOf($member['person']).'/'.$phone['enrollment']->public_id;

        $first = $this->callOperation('DELETE', $path, headers: $member['headers']);
        $second = $this->callOperation('DELETE', $path, headers: $member['headers']);

        $first->assertStatus(200)->assertJsonPath('id', $phone['enrollment']->public_id)->assertJsonPath('name', 'Sample phone');
        $this->assertNotNull($first->json('revokedAt'));
        $this->assertSame($first->getContent(), $second->getContent());
        $this->check($this->codeOfPhone($phone, $member['person']), $reader)->assertJsonPath('reason', 'enrollmentRevoked');
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $phone['enrollment']->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_an_admin_revokes_another_persons_phone_only_behind_a_recent_reauthentication(): void
    {
        $person = $this->people->person();
        $phone = $this->phoneOf($person);
        $admin = $this->admin([Area::Access->value => Level::View, Area::Members->value => Level::View], [Permission::AccessBadgeEnrollmentRevoke]);
        $viewer = $this->admin([Area::Access->value => Level::View, Area::Members->value => Level::View]);
        $manager = $this->admin([Area::Access->value => Level::Manage, Area::Members->value => Level::Manage]);
        $path = $this->enrollmentsOf($person).'/'.$phone['enrollment']->public_id;

        $this->callOperation('DELETE', $path, headers: $viewer['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->reauthentications(true);
        $this->callOperation('DELETE', $path, headers: $manager['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->reauthentications(false);
        $this->callOperation('DELETE', $path, headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($phone['enrollment']->id)->value('revoked_at'));
        $this->reauthentications(true);
        $this->callOperation('DELETE', $path, headers: $admin['headers'])->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $phone['enrollment']->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$admin['person']->public_id, 'revokeBadgeEnrollment'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_an_enrollment_under_another_persons_path_is_not_found_and_is_left_as_it_is(): void
    {
        $member = $this->callers->signedIn();
        $phone = $this->phoneOf($member['person']);
        $other = $this->callers->signedIn();

        $this->callOperation('DELETE', $this->enrollmentsOf($other['person']).'/'.$phone['enrollment']->public_id, headers: $other['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', $this->enrollmentsOf($member['person']).'/'.$this->ids->next()->value, headers: $member['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertNull($this->stored(BadgeEnrollment::class)->whereKey($phone['enrollment']->id)->value('revoked_at'));
    }

    public function test_an_undeclared_field_and_a_key_that_is_not_32_bytes_of_base64url_are_refused(): void
    {
        $member = $this->callers->signedIn();
        $path = $this->enrollmentsOf($member['person']);
        $phone = $this->phoneOf($member['person']);
        $good = PhoneKey::make()->publicKey();

        $this->callOperation('POST', $path, ['publicKey' => $good, 'personId' => 'x'], $member['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('GET', $path.'?name=Sample', headers: $member['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperation('DELETE', $path.'/'.$phone['enrollment']->public_id.'?reason=lost', headers: $member['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        foreach ([[], ['publicKey' => ''], ['publicKey' => substr($good, 0, 42)], ['publicKey' => $good.'A'], ['publicKey' => substr($good, 0, 42).'B'], ['publicKey' => strtr($good, '-_', '+/').'='], ['publicKey' => 7]] as $body) {
            $this->callOperation('POST', $path, $body, $member['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['publicKey']]]);
        }
        foreach (['', str_repeat('a', 101)] as $name) {
            $this->callOperation('POST', $path, ['publicKey' => $good, 'name' => $name], $member['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        }
        $this->assertSame(1, $this->stored(BadgeEnrollment::class)->where('person_id', $member['person']->id)->count());
    }

    /**
     * Whether the reauthentications a call asks are given.
     *
     * @param  bool  $given  Whether they are.
     */
    private function reauthentications(bool $given): void
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = $given;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
    }
}
