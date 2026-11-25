<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Notifications\Audience;
use App\Models\Notifications\NotificationPreference;
use App\Services\Recovery\RecoveryNotices;
use Tests\ApiTestCase;

/**
 * What a person chose for each notification, through its operations (docs/design.md NTF-3, NTF-9, MSG-9,
 * SEC-10, SEC-62): the list of every notification that tells people one by one with the person's choice
 * or its own, and a change of one choice, which the sender then follows; a notice that cannot be switched
 * off keeps a channel; text needs consent; another person's choices are answered as a person who does
 * not exist.
 */
final class NotificationPreferenceOperationsTest extends NotificationChoicesTestCase
{
    /** The fields of a choice, in their order. */
    private const array FIELDS = ['etag', 'notificationKey', 'channels', 'canBeTurnedOff', 'everywhere', 'chosen', 'wanted', 'chosenChannels'];

    public function test_a_person_lists_their_choices_with_the_defaults_where_they_made_none_and_no_shared_place(): void
    {
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $posted = $this->declareNotification(audience: Audience::Channel);
        [$person, $own] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView]);

        $answer = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", headers: $own);

        $answer->assertStatus(200);
        $this->assertSame('no-store', $answer->headers->get('Cache-Control'), 'A person\'s choices are never stored along the way.');
        $items = array_column((array) $answer->json('items'), null, 'notificationKey');
        $this->assertArrayNotHasKey($posted->key, $items, 'A post to a shared place is nobody\'s to choose.');
        $this->assertSame(self::FIELDS, array_keys($items[$optional->key]));
        $this->assertSame(['notificationKey' => $optional->key, 'channels' => ['email', 'chatDirectMessage'], 'canBeTurnedOff' => true, 'everywhere' => false, 'chosen' => false, 'wanted' => true, 'chosenChannels' => ['email', 'chatDirectMessage']], ApiTestCase::withoutTags($items[$optional->key]));
    }

    public function test_a_notice_about_a_failed_payment_is_listed_as_going_everywhere(): void
    {
        [$person, $own] = $this->signedInWithPersonalToken([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView]);

        $items = array_column((array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", headers: $own)->assertStatus(200)->json('items'), null, 'notificationKey');

        $this->assertTrue($items[RecoveryNotices::PAYMENT_FAILED]['everywhere']);
        $this->assertFalse($items[RecoveryNotices::PAYMENT_FAILED]['canBeTurnedOff']);
    }

    public function test_a_person_changes_a_choice_and_the_notice_goes_on_the_channels_chosen_in_their_order(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat']);
        $notice = $this->declareNotification(canBeTurnedOff: true);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit, Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView], person: $person);
        $account = $this->tieChat($person, $plugin);

        $changed = $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$notice->key}", ['channels' => ['chatDirectMessage', 'email']], $this->withRowTagOf("/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", 'notificationKey', $notice->key, $own));
        $this->sendTo($notice, $person);

        $changed->assertStatus(200)->assertJsonPath('chosen', true)->assertJsonPath('wanted', true)->assertJsonPath('chosenChannels', ['chatDirectMessage', 'email']);
        $this->assertSame('no-store', $changed->headers->get('Cache-Control'));
        $this->assertSame([['chat', $account]], $this->carried(), 'The first channel chosen is tried first.');
        $listed = array_column((array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}/notificationPreferences?limit=200", headers: $own)->json('items'), null, 'notificationKey');
        $this->assertSame(['chatDirectMessage', 'email'], $listed[$notice->key]['chosenChannels']);
    }

    public function test_a_notice_switched_off_is_sent_on_none_and_one_that_cannot_be_is_refused_none(): void
    {
        $this->transport();
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit], person: $person);

        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$optional->key}", ['channels' => []], $own)
            ->assertStatus(200)->assertJsonPath('wanted', false)->assertJsonPath('chosenChannels', []);
        $refused = $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$kept->key}", ['channels' => []], $own);
        $this->sendTo($optional, $person);
        $this->sendTo($kept, $person);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'channelNeeded')->assertJsonStructure(['error' => ['fields' => ['channels']]]);
        $this->assertSame([['email', $this->emailOf($person)]], $this->carried(), 'Only the notice that cannot be switched off went.');
        $this->assertSame(0, (new NotificationPreference)->newQuery()->where('person_id', $person->id)->where('notification_key', $kept->key)->count());
    }

    public function test_a_notice_that_cannot_be_switched_off_still_goes_where_no_channel_chosen_works(): void
    {
        $this->transport();
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit], person: $person);

        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$kept->key}", ['channels' => ['chatDirectMessage']], $own)->assertStatus(200);
        $this->sendTo($kept, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried(), 'With no chat account, the notice falls back to its own channels.');
    }

    public function test_a_notice_that_cannot_be_switched_off_falls_back_when_its_one_chosen_channel_is_refused_at_hand_over(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat']);
        $kept = $this->declareNotification(canBeTurnedOff: false);
        $optional = $this->declareNotification(canBeTurnedOff: true);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit], person: $person);
        $this->outbox->refused[] = $this->tieChat($person, $plugin);
        foreach ([$kept, $optional] as $notice) {
            $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$notice->key}", ['channels' => ['chatDirectMessage']], $own)->assertStatus(200);
        }

        $this->sendTo($kept, $person);
        $this->sendTo($optional, $person);

        $this->assertSame([['email', $this->emailOf($person)]], $this->carried(), 'The notice that cannot be switched off went by email once chat refused it; the one that can went nowhere else.');
    }

    public function test_text_is_chosen_only_with_consent_and_a_channel_the_notice_does_not_go_on_is_refused(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $texted = $this->declareTextNotice();
        $mailed = $this->declareNotification(canBeTurnedOff: true);
        $person = $this->knownPerson();
        [, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceMineEdit], person: $person);
        $path = "/api/v1/people/{$person->public_id}/notificationPreferences/{$texted->key}";

        $this->callOperation('PUT', $path, ['channels' => ['text']], $own)
            ->assertStatus(422)->assertJsonPath('error.code', 'consentNeeded');
        $this->callOperation('PUT', "/api/v1/people/{$person->public_id}/notificationPreferences/{$mailed->key}", ['channels' => ['text']], $own)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['channels']]]);
        $this->callOperation('PUT', $path, ['channels' => ['email', 'email']], $own)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['channels']]]);
        $this->consent($person, $this->phone($person, '+1 555 010 4480'));
        $this->callOperation('PUT', $path, ['channels' => ['text']], $own)->assertStatus(200)->assertJsonPath('chosenChannels', ['text']);
        $this->sendTo($texted, $person);

        $this->assertSame([['text', '+15550104480']], $this->carried());
    }

    public function test_another_persons_choices_an_unknown_notice_and_an_undeclared_field_are_refused(): void
    {
        $notice = $this->declareNotification(canBeTurnedOff: true);
        $posted = $this->declareNotification(audience: Audience::Channel);
        $subject = $this->people->person();
        [, $asStranger] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesNotificationPreferenceMineEdit]);
        [$admin, $asAdmin] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesNotificationPreferenceMineEdit]);
        $this->permissions->reach($admin->publicId(), $subject->public_id);
        $base = "/api/v1/people/{$subject->public_id}/notificationPreferences";

        $notTheirs = $this->callOperation('GET', $base, headers: $asStranger);
        $missing = $this->callOperation('GET', "/api/v1/people/{$this->unknownId()->value}/notificationPreferences", headers: $asStranger);
        $changeNotTheirs = $this->callOperation('PUT', "{$base}/{$notice->key}", ['channels' => ['email']], $asStranger);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing->assertStatus(403);
        $this->assertSame($missing->json('error'), $notTheirs->json('error'));
        $changeNotTheirs->assertStatus(403);
        $this->callOperation('PUT', "{$base}/{$notice->key}", ['channels' => ['email'], 'wanted' => true], $asAdmin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['wanted']]]);
        $this->callOperation('PUT', "{$base}/test.noSuchNotice", ['channels' => ['email']], $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', "{$base}/{$posted->key}", ['channels' => ['chatChannel']], $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', "{$base}/{$notice->key}", ['channels' => ['email']], $this->withRowTagOf("{$base}?limit=200", 'notificationKey', $notice->key, $asAdmin))->assertStatus(200)->assertJsonPath('chosenChannels', ['email']);
        $this->callOperation('GET', $base, headers: $asAdmin)->assertStatus(200);
        $this->assertSame(0, (new NotificationPreference)->newQuery()->where('person_id', $subject->id)->where('notification_key', '!=', $notice->key)->count());
    }

    public function test_listing_refuses_what_its_declarations_refuse(): void
    {
        [$person, $as] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView]);
        $path = "/api/v1/people/{$person->public_id}/notificationPreferences";

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $path.'?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?limit=201', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit']]]);
        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $path.'?limit=1&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $this->assertLessThan(0, strcmp((string) $first->json('items.0.notificationKey'), (string) $second->json('items.0.notificationKey')), 'The pages follow one another in key order.');
    }
}
