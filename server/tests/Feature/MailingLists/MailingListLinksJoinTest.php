<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\MailingLists\ListSubscription;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Seams\SinglePurposeLinkTypes;
use Illuminate\Support\Facades\DB;

/**
 * Where mailing lists meet single-purpose links (docs/design.md MSG-3, MSG-5, SEC-32): a link that confirms
 * a sign-up works once, so its request stops standing in the very transaction that confirms it; and a
 * token with no person, which stands for an address, reaches that address's record and nothing else even
 * with a key beside it.
 */
final class MailingListLinksJoinTest extends MailingListsTestCase
{
    public function test_confirming_a_sign_up_makes_its_request_stop_standing_in_the_same_transaction(): void
    {
        $list = $this->lists->subscribed();
        [$request, $secret] = $this->lists->signUp($list);
        $token = $this->exchanged($secret);
        $types = $this->app->make(SinglePurposeLinkTypes::class);
        $this->assertTrue($types->stands(SinglePurposeLinkType::ConfirmSubscription, $request->public_id));

        $inside = [];
        DB::transaction(function () use ($request, $types, &$inside): void {
            $confirmed = $this->app->make(ListSubscriptions::class)->confirm($request);
            $inside = [$confirmed instanceof ListSubscription, $types->stands(SinglePurposeLinkType::ConfirmSubscription, $request->public_id)];
        });

        $this->assertSame([true, false], $inside, 'Confirmed, the request no longer stands inside the transaction that confirmed it.');
        $this->callOperation('POST', '/api/v1/listSubscriptionConfirmations', [], $token)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_a_token_with_no_person_with_a_key_beside_it_reaches_its_address_s_record_and_nothing_else(): void
    {
        $address = $this->lists->address();
        $list = $this->lists->subscribed();
        $person = $this->people->person();
        $token = $this->exchanged($this->lists->manageSecret($address));
        $maker = $this->people->person();
        $this->app->make(SystemAdmins::class)->make($maker);
        $key = $this->app->make(IntegrationKeyService::class)->make('Sample key '.$this->ids->next()->value, [Permission::SystemRoleView], null, null, $maker->publicId());
        $both = [...$token, 'MH-Integration-Key' => $key->text->text()];

        $this->callOperation('GET', '/api/v1/addressSubscriptions', headers: $both)->assertStatus(200)->assertJsonPath('address', $address->address);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/listSubscriptions', headers: $both)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/mailingLists/'.$list->public_id, headers: $both)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/roles', headers: $both)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/roles', headers: ['MH-Integration-Key' => $key->text->text()])->assertStatus(200);
    }
}
