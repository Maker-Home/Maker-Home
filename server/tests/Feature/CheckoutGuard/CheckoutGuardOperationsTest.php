<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\CheckoutGuard\TestChallengePlugin;

/**
 * The operations of the checkout guard (docs/design.md SEC-12, SEC-15, SEC-29, SEC-55, API-1): anyone
 * reads how checkout stands, with the challenge to show; an admin pauses and resumes it in one step,
 * audited; and the sources the guard alerts on are listed, an email address and a card by kind alone.
 * None of them names a record in its path, so none can be called with another person's id.
 */
final class CheckoutGuardOperationsTest extends CheckoutGuardTestCase
{
    public function test_anyone_reads_checkout_open_with_no_front_and_the_answer_is_not_stored(): void
    {
        $response = $this->callOperation('GET', '/api/v1/checkoutState');

        $response->assertStatus(200)->assertExactJson(['state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_challenged_checkout_shows_a_challenge_for_the_connections_own_address_whose_answer_starts_one(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 1);
        $this->guard()->noteOutcome(new CheckoutAttempt($this->ownAddress()), null, false);
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $response = $this->callOperation('GET', '/api/v1/checkoutState', headers: ['X-Forwarded-For' => '203.0.113.50', 'CF-Connecting-IP' => '203.0.113.51']);

        $response->assertStatus(200)->assertJsonPath('state', 'challenged')->assertJsonPath('challenge.parameters.siteKey', 'sampleSiteKey');
        $this->assertSame($address, TestChallengePlugin::$lastAddress, 'With no front, the address is the connection\'s own; a forwarded header is not believed.');
        $challengeId = (string) $response->json('challenge.challengeId');
        $this->assertStringNotContainsString('.', $challengeId);
        $this->assertTrue($this->guard()->mayStart(new CheckoutAttempt($address), $this->passingAnswer($challengeId)));
    }

    public function test_where_no_challenge_can_be_issued_checkout_reads_paused(): void
    {
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 1);
        $this->guard()->noteOutcome(new CheckoutAttempt($this->ownAddress()), null, false);
        TestChallengePlugin::$refusing = true;

        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)
            ->assertExactJson(['state' => 'paused', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
    }

    public function test_an_undeclared_input_field_is_refused_by_each_operation(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemCheckoutManage);
        $this->permissions->hold($adminId, Permission::SystemCheckoutView);

        $this->callOperation('GET', '/api/v1/checkoutState?form=donation')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['form']]]);
        $this->callOperation('PUT', '/api/v1/checkoutState/pause', ['reason' => 'Testing.', 'until' => 'tomorrow'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperation('DELETE', '/api/v1/checkoutState/pause?reason=done', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('GET', '/api/v1/checkoutAlerts?source=address', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['source']]]);
        $this->assertSame(0, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
    }

    public function test_an_admin_pauses_checkout_in_one_step_audited_and_a_second_pause_is_the_same_one(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemCheckoutManage);

        $response = $this->callOperation('PUT', '/api/v1/checkoutState/pause', ['reason' => 'Declines from many addresses at once.'], $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'cause', 'reason', 'pausedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('cause', 'byHand')->assertJsonPath('reason', 'Declines from many addresses at once.');
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_kind', 'checkoutPause')->where('record_public_id', $id)->first();
        $this->assertNotNull($entry);
        $this->assertSame($adminId->value, $entry->actor_person_id);
        $this->assertSame('pausePublicCheckout', $entry->operation_id);
        $this->callOperation('GET', '/api/v1/checkoutState')->assertJsonPath('state', 'paused')->assertJsonPath('pauseCause', 'byHand')
            ->assertJsonPath('pausedAt', $response->json('pausedAt'));
        $this->assertSame('checkoutPaused', $this->refusalCode($this->guard()->mayStart(new CheckoutAttempt($this->ownAddress()), null)));

        $this->callOperation('PUT', '/api/v1/checkoutState/pause', ['reason' => 'Again.'], $as)->assertStatus(200)
            ->assertJsonPath('id', $id)->assertJsonPath('reason', 'Declines from many addresses at once.');
        $this->assertSame(1, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
        $this->callOperation('PUT', '/api/v1/checkoutState/pause', [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_an_admin_resumes_checkout_in_one_step_audited_and_a_resume_with_none_held_changes_nothing(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemCheckoutManage);
        $id = (string) $this->callOperation('PUT', '/api/v1/checkoutState/pause', ['reason' => 'For the test.'], $as)->json('id');

        $response = $this->callOperation('DELETE', '/api/v1/checkoutState/pause', headers: $as);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_kind', 'checkoutPause')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperation('GET', '/api/v1/checkoutState')->assertJsonPath('state', 'open');
        $this->assertTrue($this->guard()->mayStart(new CheckoutAttempt($this->ownAddress()), null));

        $this->callOperation('DELETE', '/api/v1/checkoutState/pause', headers: $as)->assertStatus(204);
        $this->assertSame(2, DB::table('audit_entries')->where('record_public_id', $id)->count());
    }

    public function test_the_pause_and_the_alerts_refuse_what_their_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [$viewerId, $viewer] = $this->person();
        $this->permissions->hold($viewerId, Permission::SystemCheckoutView);
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemCheckoutManage);
        $this->permissions->hold($memberId, Permission::SystemCheckoutView);

        foreach ([['PUT', '/api/v1/checkoutState/pause', ['reason' => 'No.']], ['DELETE', '/api/v1/checkoutState/pause', null], ['GET', '/api/v1/checkoutAlerts', null]] as [$method, $uri, $body]) {
            $this->callOperation($method, $uri, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperation($method, $uri, $body, $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation($method, $uri, $body, $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->callOperation('PUT', '/api/v1/checkoutState/pause', ['reason' => 'No.'], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'system.checkout.manage');
        $this->assertSame(0, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
    }

    public function test_the_alerts_list_each_source_at_the_first_number_naming_only_what_is_kept_as_it_is(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->hold($viewerId, Permission::SystemCheckoutView);
        $this->settings->set(CheckoutGuardSettings::CHALLENGE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 3);
        $address = $this->ownAddress();
        $email = $this->ownEmail();
        $eventId = $this->ids->next()->value;
        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($email, $address, $eventId));
        $this->guard()->noteOutcome($this->checkoutAttempt($this->ownEmail()), null, false);
        $this->guard()->noteOutcome($this->checkoutAttempt($email, $address), null, true);

        $response = $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $items = (array) $response->json('items');
        $bySource = array_column($items, null, 'source');
        $sources = array_keys($bySource);
        sort($sources);
        $this->assertSame(['address', 'emailAddress', 'event'], $sources, 'The other email address declined once, under the number.');
        $this->assertSame($address, $bySource['address']['subject']);
        $this->assertSame(4, $bySource['address']['attempts']);
        $this->assertSame(3, $bySource['address']['declines']);
        $this->assertTrue($bySource['address']['pauseReached']);
        $this->assertNull($bySource['emailAddress']['subject'], 'An email address is kept only as a fingerprint.');
        $this->assertSame($eventId, $bySource['event']['subject']);
        $this->assertStringNotContainsString('example.org', (string) $response->getContent());

        $first = $this->callOperation('GET', '/api/v1/checkoutAlerts?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $first->json('items'));
        $next = $this->callOperation('GET', '/api/v1/checkoutAlerts?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $next->json('items'));
        $this->assertNotSame($first->json('items.0'), $next->json('items.0'));
        $this->callOperation('GET', '/api/v1/checkoutAlerts?cursor=made-up', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->travel(61)->minutes();
        $this->assertSame([], $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->json('items'), 'A source leaves the list once its declines leave the window.');
    }

    /**
     * The code of the guard's refusal.
     *
     * @param  true|Refusal  $answer  The guard's answer.
     */
    private function refusalCode(true|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->code->value;
    }
}
