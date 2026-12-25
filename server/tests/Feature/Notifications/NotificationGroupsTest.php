<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\NotificationGroup;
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
 * The groups of a person's notifications and the change of a group: every notification to people is in a group
 * its part declares, and a group is saved one choice at a time, each held to its own tag (NTF-3, POR-9).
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

    public function test_setting_one_choice_leaves_the_tags_of_the_others_as_the_list_gave_them(): void
    {
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $person);
        $items = $this->listOf($person, $own);

        $first = $this->setChoice($person, $optional->key, [], $items[$optional->key]['etag'], $own);
        $listed = $this->listOf($person, $own);
        $second = $this->setChoice($person, $kept->key, ['chatDirectMessage'], $items[$kept->key]['etag'], $own);

        $first->assertStatus(200);
        $this->assertNotSame($items[$optional->key]['etag'], $listed[$optional->key]['etag'], 'The choice set has a new tag.');
        foreach ($items as $key => $item) {
            if ($key !== $optional->key) {
                $this->assertSame($item['etag'], $listed[$key]['etag'], "{$key} keeps the tag the list gave it.");
            }
        }
        $second->assertStatus(200)->assertJsonPath('chosenChannels', ['chatDirectMessage']);
        $this->assertSame([], $this->listOf($person, $own)[$optional->key]['chosenChannels'], 'A group is saved one choice at a time, each with the tag the first read gave it.');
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
     * Set a person's choice for one notification.
     *
     * @param  Person  $person  The person.
     * @param  string  $key  The notification's key.
     * @param  list<string>  $channels  The channels wanted.
     * @param  string  $tag  The choice's tag, as the list gave it.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function setChoice(Person $person, string $key, array $channels, string $tag, array $as): TestResponse
    {
        return $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$key}", ['channels' => $channels], [...$as, 'If-Match' => $tag]);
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
