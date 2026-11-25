<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Notifications\ChatAccount;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\HidingPermissionAnswer;

/**
 * Tying a chat account to a person the caller reaches and may not name (docs/design.md R129, SEC-10):
 * the answer would be the person's record, which is not given, so the operation answers exactly as for
 * an id that names nobody, before its input is looked at, and ties nothing. Untying one answers no
 * record and is about the person all the same, so it is answered the same way and unties nothing.
 */
final class TieChatAccountHiddenPersonTest extends NotificationsTestCase
{
    public function test_a_person_the_caller_may_not_name_is_answered_as_an_unknown_id_and_nothing_is_tied(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $hiding = new HidingPermissionAnswer($this->permissions);
        $hiding->hide($person->publicId(), VisibilityClass::Name);
        $this->app->instance(PermissionAnswer::class, $hiding);
        $entries = DB::table('audit_entries')->where('record_type', 'chatAccount')->count();

        $badInput = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => ''], $as);
        $tie = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => 'U0001SAMPLE'], $as);
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/chatAccounts', ['pluginId' => $chat->id->value, 'account' => ''], $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $tie->getContent());
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame($entries, DB::table('audit_entries')->where('record_type', 'chatAccount')->count());
    }

    public function test_untying_the_account_of_a_person_the_caller_may_not_name_is_answered_as_an_unknown_id_and_nothing_is_untied(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountCreate, Permission::MessagesChatAccountDelete, Permission::MessagesChatTransportView]);
        $person = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $this->tieChat($person, $chat);
        $hiding = new HidingPermissionAnswer($this->permissions);
        $hiding->hide($person->publicId(), VisibilityClass::Name);
        $this->app->instance(PermissionAnswer::class, $hiding);
        $entries = DB::table('audit_entries')->where('record_type', 'chatAccount')->count();

        $badInput = $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value.'?force=1', headers: $as);
        $untie = $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, headers: $as);
        $unknown = $this->callOperation('DELETE', '/api/v1/people/'.$this->unknownId()->value.'/chatAccounts/'.$chat->id->value.'?force=1', headers: $as);

        $this->assertSame($unknown->assertStatus(403)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $untie->getContent());
        $this->assertSame(1, (new ChatAccount)->newQuery()->where('person_id', $person->id)->count(), 'The account is still tied.');
        $this->assertSame(0, DB::table('untied_chat_accounts')->where('person_id', $person->id)->count(), 'Nothing is kept as untied by hand.');
        $this->assertSame($entries, DB::table('audit_entries')->where('record_type', 'chatAccount')->count());
    }
}
