<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\NotificationGroup;
use App\Models\Notifications\NotificationPreference;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationNotices;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleNotices;
use App\Services\SessionRequests\SessionRequestNotices;
use App\Support\ActedBy;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Permissions\StartingRoles;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The groups of a person's notifications and the change of a group at once (docs/design.md NTF-3, POR-9):
 * every notification to people is in a group its part declares, which the list of a person's choices
 * gives, a notice to a role as any other, and a post to a destination is in none; a notice to a role is
 * listed only for a person it tells now; and one batch changes several
 * choices, every one or none, each held to its tag and to the rule that a notice which cannot be switched
 * off keeps a channel, by the person alone.
 */
final class NotificationGroupsTest extends NotificationChoicesTestCase
{
    public function test_every_notice_to_people_is_in_a_group_and_the_list_gives_it(): void
    {
        $person = $this->people->person();
        [, $own] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], $person);

        $items = $this->listOf($person, $own);

        foreach ($this->app->make(NotificationCatalogue::class)->all() as $entry) {
            $this->assertSame($entry->audience->isPersonal(), $entry->group instanceof NotificationGroup, "{$entry->key} is in a group exactly where it is not a post to a destination.");
        }
        $this->assertNotSame([], $items);
        foreach ($items as $key => $item) {
            $this->assertContains($item['group'], ['billing', 'membershipAndAccount', 'classesAndEvents', 'teaching', 'security'], "{$key} is listed in its group.");
        }
        $this->assertSame('classesAndEvents', $items[CertificationNotices::GRANTED]['group']);
        [, $asAdmin] = $this->signedIn([Permission::MessagesNotificationView]);
        $this->callOperation('GET', '/api/v1/notifications/'.CertificationNotices::PERMISSIONS_CHANGED, headers: $asAdmin)->assertStatus(200)->assertJsonPath('group', 'teaching');
    }

    public function test_a_notice_to_a_role_is_listed_only_for_a_person_it_tells(): void
    {
        $member = $this->people->person();
        [, $asMember] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], $member);
        $sessions = $this->holding(StartingRoles::EVENTS);
        [, $asSessions] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], $sessions);
        $admin = $this->holding(StartingRoles::SYSTEM_ADMIN);
        [, $asAdmin] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], $admin);

        $memberItems = $this->listOf($member, $asMember);
        $sessionsItems = $this->listOf($sessions, $asSessions);
        $adminItems = $this->listOf($admin, $asAdmin);

        $this->assertArrayNotHasKey(SessionRequestNotices::SUGGESTED, $memberItems, 'A person who holds no role is given no notice to one.');
        $this->assertArrayNotHasKey(CertificationNotices::PERMISSIONS_CHANGED, $memberItems);
        $this->assertSame('teaching', $sessionsItems[SessionRequestNotices::SUGGESTED]['group'], 'A notice to a role is listed under the group of what it is about.');
        $this->assertArrayNotHasKey(RoleNotices::NEEDED_CERTIFICATION_STOPPED, $sessionsItems, 'The board\'s notice is not the events role\'s.');
        $this->assertArrayHasKey(RoleNotices::NEEDED_CERTIFICATION_STOPPED, $adminItems, 'A system admin is given every notice to a role.');
        $this->assertArrayHasKey(CertificationNotices::PERMISSIONS_CHANGED, $adminItems);
    }

    public function test_a_batch_changes_several_choices_at_once_and_answers_each(): void
    {
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $person);
        $items = $this->listOf($person, $own);

        $response = $this->batch($person, [
            ['notificationKey' => $optional->key, 'etag' => $items[$optional->key]['etag'], 'channels' => []],
            ['notificationKey' => $kept->key, 'etag' => $items[$kept->key]['etag'], 'channels' => ['chatDirectMessage']],
        ], $own);

        $response->assertStatus(200);
        $this->assertSame([$optional->key, $kept->key], array_column((array) $response->json('notificationPreferences'), 'notificationKey'));
        $this->assertSame([[false, []], [true, ['chatDirectMessage']]], array_map(static fn (array $row): array => [$row['wanted'], $row['chosenChannels']], (array) $response->json('notificationPreferences')));
        $listed = $this->listOf($person, $own);
        $this->assertSame([], $listed[$optional->key]['chosenChannels']);
        $this->assertSame(['chatDirectMessage'], $listed[$kept->key]['chosenChannels']);
    }

    public function test_a_batch_that_would_switch_off_a_notice_that_must_reach_the_person_or_carries_a_stale_tag_writes_nothing(): void
    {
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $person);
        $items = $this->listOf($person, $own);
        $optionalOff = ['notificationKey' => $optional->key, 'etag' => $items[$optional->key]['etag'], 'channels' => []];

        $guarded = $this->batch($person, [$optionalOff, ['notificationKey' => $kept->key, 'etag' => $items[$kept->key]['etag'], 'channels' => []]], $own);
        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$kept->key}", ['channels' => ['email']], $this->withRowTagOf("/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", 'notificationKey', $kept->key, $own))->assertStatus(200);
        $stale = $this->batch($person, [$optionalOff, ['notificationKey' => $kept->key, 'etag' => $items[$kept->key]['etag'], 'channels' => ['chatDirectMessage']]], $own);

        $guarded->assertStatus(422)->assertJsonPath('error.code', 'channelNeeded')->assertJsonStructure(['error' => ['fields' => ['changes.1.channels']]]);
        $stale->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame(0, (new NotificationPreference)->newQuery()->where('person_id', $person->id)->where('notification_key', $optional->key)->count(), 'Neither batch wrote the change it could make.');
    }

    public function test_a_batch_is_the_persons_own_and_names_only_notices_they_choose_for(): void
    {
        $notice = $this->declareNotification(canBeTurnedOff: true);
        $subject = $this->knownPerson();
        [, $asSubject] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $subject);
        [, $asStranger] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesNotificationPreferenceMineEdit]);
        $tag = $this->listOf($subject, $asSubject)[$notice->key]['etag'];

        $notTheirs = $this->batch($subject, [['notificationKey' => $notice->key, 'etag' => $tag, 'channels' => []]], $asStranger);
        $roleNotice = $this->batch($subject, [['notificationKey' => RoleNotices::NEEDED_CERTIFICATION_STOPPED, 'etag' => $tag, 'channels' => ['email']]], $asSubject);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $roleNotice->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['changes.0.notificationKey']]]);
        $this->assertSame(0, (new NotificationPreference)->newQuery()->where('person_id', $subject->id)->count());
    }

    /**
     * A person on file who holds a starting role, as it is given.
     *
     * @param  string  $name  The starting role's name.
     */
    private function holding(string $name): Person
    {
        $person = $this->people->person();
        $role = (new Role)->newQuery()->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));

        return $person;
    }

    /**
     * The person's choices as their list gives them, by notification key.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function listOf(Person $person, array $as): array
    {
        $items = (array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", headers: $as)->assertStatus(200)->json('items');
        $this->assertLessThan(200, count($items), 'One page holds every choice.');

        return array_column($items, null, 'notificationKey');
    }

    /**
     * Send a batch of changes to a person's choices.
     *
     * @param  Person  $person  The person.
     * @param  list<array<string, mixed>>  $changes  The changes.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function batch(Person $person, array $changes, array $as): TestResponse
    {
        return $this->callOperation('POST', "/api/v1/people/{$person->public_id}/notificationPreferences/batchChange", ['changes' => $changes], $as);
    }

    public function test_a_change_of_one_role_notice_is_not_found_for_a_person_it_does_not_tell(): void
    {
        $member = $this->knownPerson();
        [, $asMember] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $member);
        $holder = $this->holding(StartingRoles::EVENTS);
        [, $asHolder] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $holder);
        $unknown = $this->callOperation('PUT', "/api/v1/people/{$member->public_id}/notificationPreferences/test.noSuchNotice", ['channels' => ['email']], $asMember);

        $refused = $this->callOperation('PUT', "/api/v1/people/{$member->public_id}/notificationPreferences/".SessionRequestNotices::SUGGESTED, ['channels' => ['email']], $asMember);
        $told = $this->callOperation('PUT', "/api/v1/people/{$holder->public_id}/notificationPreferences/".SessionRequestNotices::SUGGESTED, ['channels' => ['email']], $this->withRowTagOf("/api/v1/people/{$holder->public_id}/notificationPreferences?limit=200", 'notificationKey', SessionRequestNotices::SUGGESTED, $asHolder));

        $this->assertSame([$unknown->status(), $unknown->json('error')], [$refused->status(), $refused->json('error')], 'A role notice the person is not told is answered as a key nothing declares.');
        $told->assertStatus(200)->assertJsonPath('chosenChannels', ['email']);
    }
}
