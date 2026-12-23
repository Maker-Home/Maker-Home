<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of messages take their record's tag (API-26, MSG-2, MSG-9): a change of a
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

    public function test_tying_a_chat_account_by_hand_takes_the_persons_tag(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$editor, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit]);
        $tie = [
            'record' => function () use ($admin, $editor): string {
                $person = $this->people->person();
                $this->permissions->authorize($admin->publicId(), $person->public_id);
                $this->permissions->authorize($editor->publicId(), $person->public_id);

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
