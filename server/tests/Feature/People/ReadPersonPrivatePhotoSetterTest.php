<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use Illuminate\Support\Facades\DB;

/**
 * Whoever may set a person's private photo is told by the person's read whether one is on record
 * (docs/design.md MEM-13, EVT-1), even where they do not see the class it is of, so nobody is offered to
 * set one over a photo they cannot see. A payer of the household sees the account of its adult and not how
 * they sign in; holding the private photo's own set, they are given it too, and the read stamps no role
 * as used for it.
 */
final class ReadPersonPrivatePhotoSetterTest extends PeopleOperationsTestCase
{
    public function test_a_caller_who_may_set_the_private_photo_is_told_whether_one_is_on_record(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());

        $before = (array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200)->json();
        $this->grantRoleTo($payer, $this->role([Permission::MembersPrivatePhotoEdit]));
        $after = (array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200)->json();

        $this->assertArrayNotHasKey('privatePhoto', $before, 'A payer alone is not given it.');
        $this->assertArrayHasKey('privatePhoto', $after, 'Who may set it is given it.');
        $this->assertNull($after['privatePhoto'], 'None is on record.');
        $this->assertArrayNotHasKey('signInAddress', $after, 'Nothing else of its class.');
    }

    public function test_the_read_leaves_the_last_use_of_the_role_that_gives_the_set_as_it_was(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->grantRoleTo($payer, $this->role([Permission::MembersPrivatePhotoEdit]));
        $grant = (int) DB::table('role_grants')->where('person_id', $payer->id)->max('id');
        $lastUse = static fn (): mixed => DB::table('role_grant_uses')->where('role_grant_id', $grant)->value('last_used_at');
        $before = $lastUse();

        $read = (array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $this->signedIn($payer))->assertStatus(200)->json();

        $this->assertArrayHasKey('privatePhoto', $read, 'Who may set it is given it.');
        $this->assertSame($before, $lastUse(), 'Working out what to show is no use of the role.');
    }
}
