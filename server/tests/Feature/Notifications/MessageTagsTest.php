<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of messages take their record's tag (docs/design.md API-26, MSG-2, MSG-9): a change of a
 * notification's wording takes the notification's, and giving and withdrawing a person's consent to texts take
 * the consent's, which is named by nothing of its own. Each, made from a tag another's change moved past, is
 * refused `changedSinceRead` and changes nothing, and is taken from the current one, answering its record with
 * the tag its read now gives.
 */
final class MessageTagsTest extends NotificationChoicesTestCase
{
    use GuardedWrites;

    public function test_each_write_of_messages_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [$person, $own] = $this->signedIn([Permission::MessagesPreferenceView, Permission::MessagesTextConsentGive, Permission::MessagesTextConsentWithdraw]);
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

        [, $manager] = $this->signedIn([Permission::MessagesNotificationView, Permission::MessagesNotificationManage]);
        $this->assertStaleRefusedAndCurrentTaken(['changeNotification' => [
            'record' => static fn (): string => '/api/v1/notifications/security.passwordChanged',
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['shortVersion' => ['body' => 'The password of {name} changed.']], $headers),
            'meanwhile' => function (string $read) use ($manager): void {
                $this->callOperation('PATCH', $read, ['shortVersion' => ['body' => 'Changed meanwhile '.bin2hex(random_bytes(3)).' for {name}.']], $this->withTagOf($read, $manager))->assertStatus(200);
            },
            'stored' => static fn (): array => DB::table('notification_wordings')->where('notification_key', 'security.passwordChanged')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        ]], $manager);
    }
}
