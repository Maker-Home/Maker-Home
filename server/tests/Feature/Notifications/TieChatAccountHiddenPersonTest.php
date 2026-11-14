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
 * an id that names nobody, before its input is looked at, and ties nothing.
 */
final class TieChatAccountHiddenPersonTest extends NotificationsTestCase
{
    public function test_a_person_the_caller_may_not_name_is_answered_as_an_unknown_id_and_nothing_is_tied(): void
    {
        $chat = $this->transport(['carriesChat']);
        [$admin, $as] = $this->signedIn([Permission::MessagesChatAccountTie]);
        $person = $this->people->person();
        $this->permissions->reach($admin->publicId(), $person->public_id);
        $hiding = new HidingPermissionAnswer($this->permissions);
        $hiding->hide($person->publicId(), VisibilityClass::Name);
        $this->app->instance(PermissionAnswer::class, $hiding);
        $entries = DB::table('audit_entries')->where('record_kind', 'chatAccount')->count();

        $badInput = $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => ''], $as);
        $tie = $this->callOperation('PUT', '/api/v1/people/'.$person->public_id.'/chatAccounts/'.$chat->id->value, ['account' => 'U0001SAMPLE'], $as);
        $unknown = $this->callOperation('PUT', '/api/v1/people/'.$this->unknownId()->value.'/chatAccounts/'.$chat->id->value, ['account' => ''], $as);

        $this->assertSame($unknown->assertStatus(404)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $tie->getContent());
        $this->assertSame(0, (new ChatAccount)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame($entries, DB::table('audit_entries')->where('record_kind', 'chatAccount')->count());
    }
}
