<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Registrations\SignatureRequests;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Registrations\MadeSignatureRequest;
use Illuminate\Support\Facades\DB;

/**
 * A signature request for a person at onboarding, made under the locks (docs/design.md SEC-10, AGR-6): the
 * maker is judged before the person, so a maker who no longer may make one is refused at the records for the
 * permission it asks, whether the person is there or merged away; to a maker who may, a person merged away is
 * not found, and one who is there is given a code.
 */
final class SignatureRequestMakerFirstTest extends PersonSignatureRequestsTestCase
{
    public function test_a_maker_who_may_not_is_refused_for_the_permission_and_one_who_may_is_answered_not_found_for_a_merged_person(): void
    {
        ['admin' => $admin, 'person' => $person] = $this->onboarding();
        $merged = $this->people->withSignIn();
        DB::transaction(static function () use ($merged, $person): void {
            $merged->forceFill(['merged_into_person_id' => $person->id])->save();
        });
        $stranger = $this->people->withSignIn();
        $requests = $this->app->make(SignatureRequests::class);

        foreach (['a person there' => $person, 'a person merged away' => $merged] as $what => $for) {
            $refused = $requests->makePersonCode($for, $this->agreement, ActedBy::person($stranger));
            $this->assertInstanceOf(Refusal::class, $refused, $what);
            $this->assertSame([RefusalCode::PermissionMissing, Permission::MembersSignatureRequestCreate], [$refused->code, $refused->permission], $what);
        }
        $gone = $requests->makePersonCode($merged, $this->agreement, ActedBy::person($admin));
        $this->assertInstanceOf(Refusal::class, $gone);
        $this->assertSame(RefusalCode::NotFound, $gone->code);
        $this->assertInstanceOf(MadeSignatureRequest::class, $requests->makePersonCode($person, $this->agreement, ActedBy::person($admin)));
    }
}
