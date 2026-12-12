<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Tests\Support\InPlace;

/**
 * A membership's page under the record head (docs/design.md MEM-6, MEM-9, MEM-11, PAY-73, ADM-1, D317): no
 * Save, Back alone to the person or to the page it was opened from, its acts in More and Switch plan where
 * Save would stand. Its presses change what a person is billed, so who may press what and what is sent has its
 * full set: each press a person is known not to be allowed is refused before anything is sent, and its refusal
 * is seen; the membership's own person is not refused for want of the permission; where the token cannot be
 * read the press is sent for the server to answer; and each press comes back to the page as it was opened.
 */
final class MembershipPageTest extends AdminTestCase
{
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The membership's page. */
    private const string PAGE = '/admin/memberships/'.self::MEMBERSHIP;

    /** The membership in the API. */
    private const string PATH = '/api/v1/memberships/'.self::MEMBERSHIP;

    /** Every permission a press of the page asks. */
    private const array EVERY = [PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete,
        PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate,
        PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MoneyAccountChargeDue, PermissionKey::MoneyMembershipRenewalDelete, PermissionKey::MoneyMembershipRenewalEdit];

    public function test_the_page_stands_under_the_record_head_with_no_save_its_acts_in_more_and_switch_plan_where_save_would_be(): void
    {
        $this->holding(...self::EVERY);
        $this->api->always('GET', self::PATH, 200, self::membership(self::MEMBERSHIP));
        $this->api->always('GET', self::PATH.'/freeMonthGrants', 200, self::page([]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($html, 'membershipHead');
        $this->assertStringContainsString('data-testid="recordHead"', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A membership has no field of its own, so no Save.');
        $this->assertStringContainsString('title="Back to Sample Person"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.self::OTHER.'"', $head);
        $this->assertStringNotContainsString('data-testid="previous"', $head, 'No list holds memberships.');
        $this->assertInOrder($head, ['data-testid="more"', 'data-testid="cancelForm"', 'data-testid="giveFreeMonthsForm"', 'data-testid="endForm"', 'data-testid="changePlanLink"']);
        $this->assertStringContainsString('data-testid="membershipStanding"', $head);
        $this->assertInOrder($html, ['href="#membershipSection"', 'href="#membershipFreeMonthsSection"', 'id="membershipSection"', 'id="membershipFreeMonthsSection"']);
        $this->assertStringNotContainsString('mh-page-header', $html);
    }

    public function test_opened_from_another_admin_page_back_leads_there_and_says_so_and_a_press_keeps_it(): void
    {
        $this->holding(...self::EVERY);
        $this->api->always('GET', self::PATH, 200, self::membership(self::MEMBERSHIP));
        $this->api->always('GET', self::PATH.'/freeMonthGrants', 200, self::page([]));
        $this->api->respond('POST', self::PATH.'/cancel', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]));

        $this->get(self::PAGE, ['Referer' => 'http://localhost/admin/people/'.self::OTHER])
            ->assertRedirect('http://localhost'.self::PAGE.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);
        $fromPerson = InPlace::part((string) $this->get(self::PAGE.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER)->getContent(), 'membershipHead');
        $fromElsewhere = InPlace::part((string) $this->get(self::PAGE.'?from=%2Fadmin%2Fbilling')->getContent(), 'membershipHead');
        $this->assertStringContainsString('action="http://localhost'.self::PAGE.'/cancel?from=%2Fadmin%2Fbilling"', $fromElsewhere, 'The press carries where the page was opened from.');
        $this->post(self::PAGE.'/cancel?from=%2Fadmin%2Fbilling', ['etag' => '"rTestTag"'])
            ->assertRedirect('http://localhost'.self::PAGE.'?from=%2Fadmin%2Fbilling');

        $this->assertStringContainsString('title="Back to Sample Person"', $fromPerson);
        $this->assertStringContainsString('title="Back to the page you came from"', $fromElsewhere);
        $this->assertStringContainsString('href="/admin/billing"', $fromElsewhere);
    }

    public function test_each_press_a_person_is_known_not_to_be_allowed_is_refused_before_anything_is_sent_and_said_on_the_page(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $change = ['id' => 'ChangeChangeChange0001', 'etag' => '"radd1e9c427741cae62753bdbc3371954"', 'membershipId' => self::MEMBERSHIP, 'fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r38098c168531f31e44ed792be83ebceb"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => 'PlanPlanPlanPlanPlan02', 'etag' => '"r61775fbb8b451e079998629624a69335"', 'name' => 'Family'], 'state' => 'scheduled', 'effectiveOn' => self::on('+21 days'),
            'invoiceId' => null, 'chargeId' => null, 'refundOrderId' => null, 'createdAt' => self::at('-1 minute')];
        $this->api->always('GET', self::PATH, 200, self::membership(self::MEMBERSHIP, ['pendingPlanChange' => $change, 'renewalHoldReasons' => ['termRefunded']]));
        $this->api->always('GET', self::PATH.'/freeMonthGrants', 200, self::page([]));
        // Cancel, Keep and Cancel change are built in for the membership's payer too, whom the read does not name,
        // so they are sent and the server decides (test_a_press_a_payer_may_make_is_sent…).
        $presses = [
            'end' => ['etag' => '"rTestTag"', 'reason' => 'Moved away.'],
            'freeMonths' => ['months' => '1', 'reason' => 'A thank you.', 'idempotencyKey' => str_repeat('ab', 16)],
            'resumeRenewal' => ['etag' => '"rTestTag"'],
            'freeMonthGrants/GrantGrantGrantGrant01/takeBack' => ['etag' => '"rTestTag"'],
        ];

        foreach ($presses as $press => $sent) {
            $this->call('POST', self::PAGE.'/'.$press, $sent, [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url(self::PAGE)))->assertRedirect(self::PAGE);
            $state = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowMembership::FROM_HEAD))->getContent(), 'membershipState');
            if (! str_starts_with($press, 'freeMonthGrants/')) {
                $this->assertStringContainsString(NoPermission::WORDS, $state, "{$press}: its refusal is said as the page's notice, since its box is not drawn.");
                $this->assertStringContainsString('data-mh-notice', $state, "{$press}: as a notice.");
            }
        }

        $writes = array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET');
        $this->assertSame([], array_values($writes), 'Nothing is sent.');
    }

    public function test_the_memberships_own_person_is_not_refused_for_want_of_the_permission_and_their_press_is_sent(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $own = ['person' => ['id' => self::ME, 'etag' => '"rf730ce3625a76b4dc6b9a97cf43db276"', 'name' => 'Sample Viewer']];
        $this->api->always('GET', self::PATH, 200, self::membership(self::MEMBERSHIP, $own));
        $this->api->respond('POST', self::PATH.'/cancel', 200, self::membership(self::MEMBERSHIP, [...$own, 'endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]));

        $this->from(self::PAGE)->post(self::PAGE.'/cancel', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertCount(1, $this->api->callsTo('POST', self::PATH.'/cancel'), 'Their own membership is theirs to cancel; the server decides.');
        $this->assertSame('"rTestTag"', $this->api->callsTo('POST', self::PATH.'/cancel')[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_press_a_payer_may_make_is_sent_though_the_membership_does_not_name_its_payer(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->always('GET', self::PATH, 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 day')]));
        $this->api->respond('POST', self::PATH.'/cancel', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]));
        $this->api->respond('POST', self::PATH.'/reactivate', 200, self::membership(self::MEMBERSHIP));
        $this->api->respond('DELETE', self::PATH.'/planChanges/ChangeChangeChange0001', 200, self::membership(self::MEMBERSHIP));

        $this->from(self::PAGE)->post(self::PAGE.'/cancel', ['etag' => '"rTestTag"']);
        $this->from(self::PAGE)->post(self::PAGE.'/keep', ['etag' => '"rTestTag"']);
        $this->from(self::PAGE)->post(self::PAGE.'/planChanges/ChangeChangeChange0001/remove');

        $this->assertCount(1, $this->api->callsTo('POST', self::PATH.'/cancel'), 'A payer who is not its person may cancel it: the server decides.');
        $this->assertCount(1, $this->api->callsTo('POST', self::PATH.'/reactivate'));
        $this->assertCount(1, $this->api->callsTo('DELETE', self::PATH.'/planChanges/ChangeChangeChange0001'));
    }

    public function test_where_the_token_cannot_be_read_the_press_is_sent_for_the_server_to_answer(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 503, self::refusal('unavailable', 'Try again in a moment.'));
        $this->api->respond('POST', self::PATH.'/end', 200, self::membership(self::MEMBERSHIP, ['standing' => 'ended']));

        $this->post(self::PAGE.'/end', ['etag' => '"rTestTag"', 'reason' => 'Moved away.']);

        $this->assertCount(1, $this->api->callsTo('POST', self::PATH.'/end'), 'Nothing is known of the person\'s permissions, so the server decides.');
    }

    public function test_a_holder_sends_each_press_with_its_tag_and_key_to_its_operation(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', self::PATH.'/cancel', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]));
        $this->api->respond('POST', self::PATH.'/end', 200, self::membership(self::MEMBERSHIP, ['standing' => 'ended']));
        $this->api->respond('POST', self::PATH.'/reactivate', 200, self::membership(self::MEMBERSHIP));
        $this->api->respond('DELETE', self::PATH.'/renewalHold', 200, self::membership(self::MEMBERSHIP));
        $this->api->respond('DELETE', self::PATH.'/planChanges/ChangeChangeChange0001', 200, self::membership(self::MEMBERSHIP));

        foreach (['cancel', 'end', 'keep', 'resumeRenewal'] as $press) {
            $this->from(self::PAGE)->post(self::PAGE.'/'.$press, ['etag' => '"rTag'.$press.'"', 'reason' => 'Moved away.'])->assertRedirect('http://localhost'.self::PAGE);
        }
        $this->from(self::PAGE)->post(self::PAGE.'/planChanges/ChangeChangeChange0001/remove')->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame('"rTagcancel"', $this->api->callsTo('POST', self::PATH.'/cancel')[0]['headers']['If-Match'] ?? null);
        $this->assertSame(['reason' => 'Moved away.'], $this->api->callsTo('POST', self::PATH.'/end')[0]['body']);
        $this->assertSame('"rTagend"', $this->api->callsTo('POST', self::PATH.'/end')[0]['headers']['If-Match'] ?? null);
        $this->assertSame('"rTagkeep"', $this->api->callsTo('POST', self::PATH.'/reactivate')[0]['headers']['If-Match'] ?? null);
        $this->assertSame('"rTagresumeRenewal"', $this->api->callsTo('DELETE', self::PATH.'/renewalHold')[0]['headers']['If-Match'] ?? null);
        $this->assertCount(1, $this->api->callsTo('DELETE', self::PATH.'/planChanges/ChangeChangeChange0001'));
    }

    /**
     * That each piece stands in the text, each after the one before.
     *
     * @param  string  $text  The text.
     * @param  list<string>  $pieces  The pieces, in order.
     */
    private function assertInOrder(string $text, array $pieces): void
    {
        $at = 0;
        foreach ($pieces as $piece) {
            $found = strpos($text, $piece, $at);
            $this->assertNotFalse($found, 'In order: '.$piece);
            $at = $found + strlen($piece);
        }
    }
}
