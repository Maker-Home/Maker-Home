<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * Tying a chat account by hand takes the person's tag (API-26, SLK-2): their record lists the account among the ways
 * to reach them, so a change of the person since it was read refuses the tie.
 */
final class MessageTagsTest extends NotificationChoicesTestCase
{
    public function test_tying_a_chat_account_by_hand_from_a_stale_tag_is_refused_and_from_the_current_one_is_taken(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountEdit, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$editor, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $this->permissions->authorize($editor->publicId(), $person->public_id);
        $read = '/api/v1/people/'.$person->public_id;
        $stale = $this->withTagOf($read, $as);
        $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
        $account = 'U'.bin2hex(random_bytes(5));

        $this->callOperation('PUT', $read.'/chatAccounts/'.$chat->id->value, ['account' => $account], $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame([], DB::table('chat_accounts')->where('person_id', $person->id)->pluck('account')->all(), 'A stale tag ties nothing.');
        $this->callOperation('PUT', $read.'/chatAccounts/'.$chat->id->value, ['account' => $account], $this->withTagOf($read, $as))
            ->assertOk()->assertJsonPath('id', $person->public_id);
        $this->assertSame([$account], DB::table('chat_accounts')->where('person_id', $person->id)->pluck('account')->all());
    }
}
