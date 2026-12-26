<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * Tying a chat account by hand takes no tag (API-26, SLK-2): it adds a member to the person's set of accounts, so a
 * change of the person meanwhile does not refuse it.
 */
final class MessageTagsTest extends NotificationChoicesTestCase
{
    public function test_tying_a_chat_account_by_hand_takes_no_tag_and_a_change_of_the_person_meanwhile_does_not_refuse_it(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [$editor, $other] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $this->permissions->authorize($editor->publicId(), $person->public_id);
        $read = '/api/v1/people/'.$person->public_id;
        $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
        $account = 'U'.bin2hex(random_bytes(5));

        $this->callOperation('POST', $read.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => $account], $as)
            ->assertCreated()->assertJsonPath('plugin.id', $chat->id->value)->assertJsonPath('account', $account);
        $this->assertSame([$account], DB::table('chat_accounts')->where('person_id', $person->id)->pluck('account')->all());
    }
}
