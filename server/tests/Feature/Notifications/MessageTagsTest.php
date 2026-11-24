<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of messages take their record's tag (docs/design.md API-26, MSG-2, MSG-9): a change of a
 * notification's wording takes the notification's, and giving and withdrawing a person's consent to texts take
 * the consent's, which is named by nothing of its own. Each, made from a tag another's change moved past, is
 * refused `changedSinceRead` and changes nothing, and is taken from the current one, answering its record with
 * the tag its read now gives. A change of a person's choice of a notification, which has no read of its own, takes
 * the tag of its row of the list of their choices, and tying a chat account by hand, which takes the place of the
 * account tied before and answers the person, takes the person's. Each is refused without it.
 */
final class MessageTagsTest extends NotificationChoicesTestCase
{
    use GuardedWrites;

    public function test_each_write_of_messages_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [$person, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesTextConsentGive, Permission::MessagesTextConsentDelete]);
        $path = "/api/v1/people/{$person->public_id}/textConsent";
        $number = $this->phone($person);
        $wording = $this->callOperation('GET', $path, headers: $own)->json('wordingVersion');
        $give = fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read, ['phone' => $number, 'wordingVersion' => $wording], $headers);
        $again = function (string $read) use ($own, $give): void {
            $this->callOperation('DELETE', $read, headers: $this->withTagOf($read, $own))->assertStatus(200);
            $this->travel(1)->minutes();
            $give($read, $this->withTagOf($read, $own))->assertStatus(200);
        };
        $stored = static fn (): array => DB::table('text_consents')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

        $this->assertStaleRefusedAndCurrentTaken(['giveTextConsent' => ['record' => static fn (): string => $path, 'write' => $give, 'meanwhile' => $again, 'stored' => $stored]], $own);
        $this->assertStaleRefusedAndCurrentTaken(['withdrawTextConsent' => [
            'record' => static fn (): string => $path,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => $again,
            'stored' => $stored,
        ]], $own);

        [, $manager] = $this->signedIn([Permission::MessagesNotificationView, Permission::MessagesNotificationEdit, Permission::MessagesNotificationPreview, Permission::MessagesNotificationSendTest]);
        try {
            $this->changeNotificationFromAStaleTagAndTheCurrentOne($manager);
        } finally {
            // The run's tests share one database: the wording is set back to its default, which leaves no row, so the next test finds the notification as it ships.
            $read = '/api/v1/notifications/security.passwordChanged';
            $this->callOperation('PATCH', $read, ['shortVersion' => ['body' => 'Hello {name}. The password of your {organization} account was changed at {when}. If you did not change it, tell an admin immediately.']], $this->withTagOf($read, $manager));
        }
    }

    /**
     * A change of a notification's wording is refused from a stale tag and taken from the current one.
     *
     * @param  array<string, string>  $manager  The headers of a caller who manages notifications.
     */
    private function changeNotificationFromAStaleTagAndTheCurrentOne(array $manager): void
    {
        $this->assertStaleRefusedAndCurrentTaken(['changeNotification' => [
            'record' => static fn (): string => '/api/v1/notifications/security.passwordChanged',
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['shortVersion' => ['body' => 'The password of {name} changed.']], $headers),
            'meanwhile' => function (string $read) use ($manager): void {
                $this->callOperation('PATCH', $read, ['shortVersion' => ['body' => 'Changed meanwhile '.bin2hex(random_bytes(3)).' for {name}.']], $this->withTagOf($read, $manager))->assertStatus(200);
            },
            'stored' => static fn (): array => DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        ]], $manager);
    }

    public function test_a_change_of_a_persons_choice_of_a_notification_takes_the_tag_of_its_row_of_their_choices(): void
    {
        $notice = $this->declareNotification(canBeTurnedOff: true);
        [$person, $own] = $this->signedIn([Permission::MessagesNotificationPreferenceView, Permission::MessagesTextConsentView, Permission::MessagesNotificationPreferenceMineEdit]);
        $list = "/api/v1/people/{$person->public_id}/notificationPreferences?limit=200";
        $path = "/api/v1/people/{$person->public_id}/notificationPreferences/{$notice->key}";
        $stored = static fn (): array => DB::table('notification_preferences')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $before = $stored();

        $this->callOperation('PUT', $path, ['channels' => ['email']], $own)->assertStatus(428)->assertJsonPath('error.code', 'ifMatchNeeded');
        $this->assertSame($before, $stored());
        $stale = $this->withRowTagOf($list, 'notificationKey', $notice->key, $own);
        $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale, 'The caller is given the choice.');
        $this->callOperation('PUT', $path, ['channels' => []], $this->withRowTagOf($list, 'notificationKey', $notice->key, $own))->assertStatus(200);
        $meanwhile = $stored();
        $this->callOperation('PUT', $path, ['channels' => ['email']], $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame($meanwhile, $stored(), 'A choice made from a stale tag changes nothing.');

        $taken = $this->callOperation('PUT', $path, ['channels' => ['email']], $this->withRowTagOf($list, 'notificationKey', $notice->key, $own))->assertStatus(200)->assertJsonPath('chosenChannels', ['email']);
        $this->assertSame(substr((string) $this->withRowTagOf($list, 'notificationKey', $notice->key, $own)[RequireIfMatch::HEADER], 2), substr((string) $taken->json('etag'), 2), 'It answers the choice with the tag its row now carries.');
    }

    public function test_tying_a_chat_account_by_hand_takes_the_persons_tag(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$editor, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink]);
        $tie = [
            'record' => function () use ($admin, $editor): string {
                $person = $this->people->person();
                $this->permissions->reach($admin->publicId(), $person->public_id);
                $this->permissions->reach($editor->publicId(), $person->public_id);

                return '/api/v1/people/'.$person->public_id;
            },
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U'.bin2hex(random_bytes(5))], $headers),
            'meanwhile' => function (string $read) use ($other): void {
                $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
            },
            'stored' => static fn (string $read): array => DB::table('chat_accounts')->whereIn('person_id', DB::table('people')->where('public_id', basename($read))->select('id'))->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        ];

        $this->assertRefusedWithoutTag(['tieChatAccount' => $tie], $as);
        $this->assertStaleRefusedAndCurrentTaken(['tieChatAccount' => $tie], $as);
    }
}
