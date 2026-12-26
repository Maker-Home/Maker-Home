<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Models\Notifications\ChatAccount;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Setting a chat account is a setter: sent twice it sets the account once, and setting the account already set
 * answers the person as they stand and writes nothing (API-26, SLK-2).
 */
final class SetPersonChatAccountAgainTest extends NotificationsTestCase
{
    public function test_setting_the_same_account_again_answers_the_person_as_they_stand_and_writes_once(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountEdit, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value;
        $entries = DB::table('audit_entries')->where('record_type', 'chatAccount')->count();

        $first = $this->callOperation('PUT', $path, ['account' => 'U0006SAMPLE'], $as)->assertOk();
        $again = $this->callOperation('PUT', $path, ['account' => 'U0006SAMPLE'], $as)->assertOk();

        $this->assertSame(ApiTestCase::withoutTags((array) $first->json()), ApiTestCase::withoutTags((array) $again->json()));
        $this->assertSame(['U0006SAMPLE'], (new ChatAccount)->newQuery()->where('person_id', $person->id)->pluck('account')->all());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'chatAccount')->count() - $entries, 'Set once: the repeat writes nothing.');
    }
}
