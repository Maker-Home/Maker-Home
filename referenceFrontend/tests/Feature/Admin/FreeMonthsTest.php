<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Services\Admin\Reauthentications;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InPlace;

/**
 * A membership's free months on its admin page (docs/design.md PAY-73), with the client faked: Give free
 * months sends how many and the reason once, under the key the page drew, through a recent
 * reauthentication; it is drawn disabled for who may not give them and where the server would refuse; a
 * refusal is drawn in its box; the grants are drawn with who gave them only where the answer names them;
 * Take back sends the grant's version tag and draws a refusal in the grant's row.
 */
final class FreeMonthsTest extends AdminTestCase
{
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    private const string GRANT = 'GrantGrantGrantGrant01';

    /** The version tag of a grant as {@see grant()} gives it. */
    private const string GRANT_TAG = '"r5d1f0c43e88f3a1b0a2c9e7d6b4a1c20"';

    public function test_giving_free_months_sends_months_and_reason_once_under_the_key_the_page_drew_through_a_reauthentication(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/freeMonthGrants', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r188ab24cee6d6245c50028c0de408d32"', 'action' => 'Give free months.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', $path.'/freeMonthGrants', 201, self::grant(['months' => 2]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $page->getContent(), $found), 'The box carries an idempotency key the page drew.');
        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/freeMonths', ['months' => '2', 'reason' => 'Ran the open night.', 'idempotencyKey' => $found[1] ?? ''])
            ->assertRedirect('/admin/memberships/'.self::MEMBERSHIP);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/freeMonths', $this->confirmed())
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)->assertSessionHas('admin.done', '2 free months were given.');

        $page->assertSee('data-testid="giveFreeMonthsForm"', false)->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/freeMonths"', false)
            ->assertSee('The member sees the reason on their invoice.')->assertSee('0 free months left');
        self::assertEveryFormCarriesTheToken($page);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['giveFreeMonths', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $sent = $this->api->callsTo('POST', $path.'/freeMonthGrants');
        $this->assertCount(2, $sent, 'Sent once, and once more after the reauthentication.');
        $this->assertSame(['months' => 2, 'reason' => 'Ran the open night.'], $sent[1]['body']);
        $this->assertSame([$found[1] ?? '', $found[1] ?? ''], [$sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key']], 'The sending after the reauthentication carries the same key, so nothing is given twice.');
    }

    public function test_after_a_give_whose_outcome_is_not_known_the_box_keeps_its_key_so_a_second_press_gives_nothing_twice(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/freeMonthGrants', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $key = str_repeat('cd', 16);

        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/freeMonths', ['months' => '1', 'reason' => 'A thank you.', 'idempotencyKey' => $key])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);
        $again = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$key.'"', false)->assertSee('The system cannot answer just now.')->assertSee('>A thank you.</textarea>', false);
    }

    public function test_months_that_are_not_a_whole_number_are_marked_on_their_field_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));

        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/freeMonths', ['months' => 'two', 'reason' => 'A thank you.', 'idempotencyKey' => str_repeat('ab', 16)]);
        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/memberships/'.self::MEMBERSHIP.'/freeMonthGrants'));
        $page->assertSee('Give a whole number of months, from 1 to 12.');
    }

    /**
     * Each refusal of giving the server answers, drawn in the box.
     *
     * @return array<string, array{int, string, string}>
     */
    public static function giveRefusals(): array
    {
        return [
            'not renewing' => [409, 'notRenewing', "You can't give free months to a membership that does not renew."],
            'own membership' => [422, 'ownRecord', "You can't give free months to your own membership. Another admin does."],
            'ended' => [409, 'membershipEnded', "You can't give free months to a membership that has lapsed or ended."],
        ];
    }

    #[DataProvider('giveRefusals')]
    public function test_a_refusal_of_giving_is_drawn_in_its_box_in_place_in_the_servers_words(int $status, string $code, string $message): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/freeMonthGrants', $status, self::refusal($code, $message));

        $this->call('POST', $page.'/freeMonths', ['months' => '1', 'reason' => 'A thank you.', 'idempotencyKey' => str_repeat('ef', 16)], [], [], InPlace::pressed(ShowMembership::FROM_GIVE, url($page)))->assertRedirect($page);
        $head = InPlace::part((string) $this->get($page, InPlace::read(ShowMembership::FROM_GIVE))->getContent(), 'membershipHead');

        $this->assertMatchesRegularExpression('#data-testid="giveFreeMonthsForm"\s+open(="")?\s+data-mh-confirm-action-opens(="")?\s*>#', $head, 'The box in More is opened again.');
        $this->assertStringContainsString('data-code="'.$code.'"', $head);
        $this->assertStringContainsString($message, html_entity_decode($head, ENT_QUOTES));
    }

    public function test_give_free_months_is_drawn_disabled_for_a_person_who_may_not_assign_memberships(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));

        self::assertControlDisabled($this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk(), 'giveFreeMonthsForm');
    }

    /**
     * Each membership the server would refuse free months, and the sentence its disabled press says.
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function notGivable(): array
    {
        $own = "You can't give free months to your own membership. Another admin does.";
        $ended = "You can't give free months to a membership that has lapsed or ended.";
        $notRenewing = "You can't give free months to a membership that does not renew.";

        return [
            'own' => [['person' => ['id' => self::ME, 'etag' => '"r3b6283bef362957fe54c678be3180eab"', 'name' => 'Sample Admin']], $own],
            'own household' => [['householdId' => 'HouseHouseHouseHouse01', 'people' => [['person' => ['id' => self::ME, 'etag' => '"r3b6283bef362957fe54c678be3180eab"', 'name' => 'Sample Admin'], 'ageBand' => null, 'state' => 'signedIn']], 'invitations' => []], $own],
            'lapsed' => [['standing' => 'lapsed'], $ended],
            'ended' => [['standing' => 'ended', 'endsOn' => self::on('-1 day')], $ended],
            'sponsored' => [['assignedWithoutCharge' => true], $notRenewing],
            'canceled' => [['canceledAt' => self::at('-1 day'), 'endsOn' => self::on('+20 days')], $notRenewing],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  The membership's fields that rule it out.
     */
    #[DataProvider('notGivable')]
    public function test_give_free_months_is_drawn_disabled_with_the_servers_sentence_where_it_would_refuse(array $fields, string $words): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, $fields));
        // The plan is read for its people only where the membership's read names them.
        $this->api->always('GET', '/api/v1/plans/PlanPlanPlanPlanPlan01', 200, self::plan('PlanPlanPlanPlanPlan01', ['peopleCovered' => 4]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        InPlace::assertDisabledIn((string) $page->getContent(), 'giveFreeMonthsForm', $words);
    }

    public function test_the_grants_are_drawn_newest_first_with_who_gave_them_only_where_the_answer_names_them(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['freeMonthsLeft' => 3]));
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP.'/freeMonthGrants', 200, self::page([
            self::grant(['reason' => 'Ran the open night.', 'months' => 2, 'givenBy' => ['id' => self::OTHER, 'etag' => '"r3b6283bef362957fe54c678be3180eab"', 'name' => 'Sample Giver'], 'givenByIntegrationKeyId' => null, 'takenBackBy' => null, 'takenBackByIntegrationKeyId' => null]),
            self::grant(['id' => 'GrantGrantGrantGrant02', 'reason' => 'Referred a friend.', 'months' => 2, 'monthsUsed' => 1]),
        ]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $html = (string) $page->getContent();

        $page->assertSeeInOrder(['Free months', '3 free months left', 'Ran the open night.', 'Sample Giver', '0 of 2 used', 'Referred a friend.', '1 of 2 used']);
        $this->assertSame(1, substr_count($html, 'data-testid="freeMonthGivenBy"'), 'Who gave a grant is drawn only where the answer names them.');
        $this->assertSame(1, substr_count($html, 'data-testid="takeBackForm"'), 'Only the grant with no month used offers Take back.');
        $page->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/freeMonthGrants/'.self::GRANT.'/takeBack"', false)->assertSee('value="'.htmlspecialchars(self::GRANT_TAG, ENT_QUOTES).'"', false);
    }

    public function test_take_back_sends_the_grants_tag_and_draws_the_servers_refusal_in_the_grants_row_in_place(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['freeMonthsLeft' => 1]));
        $this->api->answer('DELETE', '/api/v1/freeMonthGrants/'.self::GRANT, 409, self::refusal('freeMonthsUsed', "You can't take these free months back: a renewal has used one."));
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP.'/freeMonthGrants', 200, self::page([self::grant(['monthsUsed' => 1])]));
        $this->api->answer('DELETE', '/api/v1/freeMonthGrants/'.self::GRANT, 200, self::grant(['takenBackAt' => self::at('-1 minute')]));

        $this->call('POST', $page.'/freeMonthGrants/'.self::GRANT.'/takeBack', ['etag' => self::GRANT_TAG], [], [], InPlace::pressed(ShowMembership::FROM_FREE_MONTHS, url($page)))->assertRedirect($page);
        $refused = InPlace::part((string) $this->get($page, InPlace::read(ShowMembership::FROM_FREE_MONTHS))->getContent(), 'membershipFreeMonths');
        $this->call('POST', $page.'/freeMonthGrants/'.self::GRANT.'/takeBack', ['etag' => self::GRANT_TAG], [], [], InPlace::pressed(ShowMembership::FROM_FREE_MONTHS, url($page)))->assertNoContent();

        $this->assertSame([self::GRANT_TAG, self::GRANT_TAG], array_map(static fn (array $call): string => $call['headers']['If-Match'] ?? '', $this->api->callsTo('DELETE', '/api/v1/freeMonthGrants/'.self::GRANT)));
        $this->assertMatchesRegularExpression('#data-testid="freeMonthGrant".*data-code="freeMonthsUsed".*a renewal has used one\.#s', $refused);
        $this->assertStringNotContainsString('data-testid="takeBackForm"', $refused, 'A grant with a month used offers no Take back.');
    }

    public function test_take_back_is_drawn_disabled_for_a_person_who_may_not_assign_memberships(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['freeMonthsLeft' => 1]));
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP.'/freeMonthGrants', 200, self::page([self::grant()]));

        self::assertControlDisabled($this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk(), 'takeBackForm');
    }

    /**
     * A grant of free months as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function grant(array $fields = []): array
    {
        return [
            'id' => self::GRANT,
            'etag' => self::GRANT_TAG,
            'membershipId' => self::MEMBERSHIP,
            'months' => 1,
            'reason' => 'A thank you.',
            'monthsUsed' => 0,
            'givenAt' => self::at('-2 days'),
            'takenBackAt' => null,
            ...$fields,
        ];
    }

    /**
     * The fields the dialog that confirms it is you sends with its answer.
     *
     * @return array<string, string>
     */
    private function confirmed(): array
    {
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');

        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
    }
}
