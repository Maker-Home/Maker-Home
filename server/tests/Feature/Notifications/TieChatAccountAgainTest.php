<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\Permission;
use App\Models\Notifications\ChatAccount;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Tying a chat account names the plugin in the body and takes an `Idempotency-Key` (docs/design.md section 3, the
 * ruling that each of the four adds is a POST to its collection with the id in the body): a repeat with the same key
 * answers the first and ties once, the same key with another account is refused, and tying the account already tied
 * answers the person as they stand.
 */
final class TieChatAccountAgainTest extends NotificationsTestCase
{
    public function test_a_repeat_with_one_key_ties_once_and_tying_the_same_account_again_answers_the_person_as_they_stand(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->authorize($admin->publicId(), $person->public_id);
        $tie = '/api/v1/people/'.$person->public_id.'/chatAccounts';
        $key = ['Idempotency-Key' => 'tie-'.bin2hex(random_bytes(6))];
        $entries = DB::table('audit_entries')->where('record_type', 'chatAccount')->count();

        $first = $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0006SAMPLE'], [...$as, ...$key])->assertStatus(200);
        $again = $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0006SAMPLE'], [...$as, ...$key])->assertStatus(200);
        $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0007SAMPLE'], [...$as, ...$key])->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $later = $this->callOperation('POST', $tie, ['pluginId' => $chat->id->value, 'account' => 'U0006SAMPLE'], [...$as, 'Idempotency-Key' => 'tie-'.bin2hex(random_bytes(6))])->assertStatus(200);

        $this->assertSame($first->json(), $again->json());
        $this->assertSame(ApiTestCase::withoutTags((array) $first->json('contactPoints')), ApiTestCase::withoutTags((array) $later->json('contactPoints')));
        $this->assertSame(['U0006SAMPLE'], (new ChatAccount)->newQuery()->where('person_id', $person->id)->pluck('account')->all());
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'chatAccount')->count() - $entries, 'Tied once: the repeat writes nothing.');
    }
}
