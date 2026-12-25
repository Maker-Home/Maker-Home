<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Support\Challenges\ChallengeSettings;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Refusal;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\CheckoutGuard\TestChallengePlugin;
use Tests\Support\Database\CountsStatements;

/**
 * The operations of the checkout guard: how checkout stands, the pause and the resume, and the counts the guard
 * alerts on (SEC-12, SEC-15, SEC-29, SEC-55, API-1).
 */
final class CheckoutGuardOperationsTest extends CheckoutGuardTestCase
{
    use CountsStatements;

    public function test_anyone_reads_checkout_open_with_no_challenge_while_no_challenge_plugin_is_on_and_the_answer_is_not_stored(): void
    {
        $this->settings->set(ChallengeSettings::PLUGIN, $this->ids->next()->value);

        $response = $this->callOperation('GET', '/api/v1/checkoutState');

        $this->assertEquals(['state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null], self::withoutTags($response->assertStatus(200)->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_an_open_checkout_shows_a_caller_who_is_nobody_a_challenge_for_the_connections_own_address_whose_answer_starts_one(): void
    {
        $address = $this->ownAddress();
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $response = $this->callOperation('GET', '/api/v1/checkoutState', headers: ['X-Forwarded-For' => '203.0.113.50', 'CF-Connecting-IP' => '203.0.113.51']);

        $response->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('challenge.parameters.siteKey', 'sampleSiteKey')->assertJsonPath('challenge.parameters.form', 'checkout');
        $this->assertSame($address, TestChallengePlugin::$lastAddress, 'With no front, the address is the connection\'s own; a forwarded header is not believed.');
        $challengeId = (string) $response->json('challenge.challengeId');
        $this->assertStringNotContainsString('.', $challengeId);
        $this->assertTrue($this->guard()->checkStart(new CheckoutAttempt($address), $this->passingAnswer($challengeId)));
    }

    public function test_where_no_challenge_can_be_issued_checkout_reads_paused(): void
    {
        TestChallengePlugin::$refusing = true;

        $this->assertEquals(['state' => 'paused', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null], self::withoutTags($this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->json()));
    }

    public function test_an_undeclared_input_field_is_refused_by_each_operation(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemCheckoutStatePause);
        $this->permissions->grant($adminId, Permission::SystemCheckoutStateResume);
        $this->permissions->grant($adminId, Permission::SystemCheckoutAlertView);

        $this->callOperation('GET', '/api/v1/checkoutState?form=donation')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['form']]]);
        $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', ['reason' => 'Testing.', 'until' => 'tomorrow'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperationFromRead('POST', '/api/v1/checkoutState/resume?reason=done', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('GET', '/api/v1/checkoutAlerts?source=address', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['source']]]);
        $this->assertSame(0, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
    }

    public function test_an_admin_pauses_checkout_in_one_step_audited_and_a_second_pause_is_the_same_one(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemCheckoutStatePause);
        $this->permissions->grant($adminId, Permission::SystemCheckoutStateResume);

        $response = $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', ['reason' => 'Declines from many addresses at once.'], $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonPath('state', 'paused')->assertJsonPath('pauseCause', 'byHand');
        $this->assertSame($response->headers->get('ETag'), $response->json('etag'), 'It answers how checkout stands, with its new tag.');
        $id = (string) DB::table('checkout_pauses')->whereNull('resumed_at')->where('reason', 'Declines from many addresses at once.')->value('public_id');
        $entry = DB::table('audit_entries')->where('record_type', 'checkoutPause')->where('record_public_id', $id)->first();
        $this->assertNotNull($entry);
        $this->assertSame($adminId->value, $entry->actor_person_id);
        $this->assertSame('pausePublicCheckout', $entry->operation_id);
        $this->callOperation('GET', '/api/v1/checkoutState')->assertJsonPath('state', 'paused')->assertJsonPath('pauseCause', 'byHand')
            ->assertJsonPath('pausedAt', $response->json('pausedAt'));
        $this->assertSame('checkoutPaused', $this->refusalCode($this->start(new CheckoutAttempt($this->ownAddress()))));

        $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', ['reason' => 'Again.'], $as)->assertStatus(200)
            ->assertJsonPath('pausedAt', $response->json('pausedAt'));
        $this->assertSame([$id], DB::table('checkout_pauses')->whereNull('resumed_at')->pluck('public_id')->all(), 'The second pause is the same one.');
        $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
    }

    public function test_an_admin_resumes_checkout_in_one_step_audited_and_a_resume_with_none_held_changes_nothing(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->grant($adminId, Permission::SystemCheckoutStatePause);
        $this->permissions->grant($adminId, Permission::SystemCheckoutStateResume);
        $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', ['reason' => 'For the test.'], $as)->assertStatus(200);
        $id = (string) DB::table('checkout_pauses')->whereNull('resumed_at')->value('public_id');

        $response = $this->callOperationFromRead('POST', '/api/v1/checkoutState/resume', headers: $as);

        $response->assertStatus(200)->assertJsonPath('state', 'open')->assertJsonPath('pausedAt', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'checkoutPause')->where('record_public_id', $id)->orderBy('sequence')->pluck('action')->all());
        $this->callOperation('GET', '/api/v1/checkoutState')->assertJsonPath('state', 'open');
        $this->assertTrue($this->start(new CheckoutAttempt($this->ownAddress())));

        $this->callOperationFromRead('POST', '/api/v1/checkoutState/resume', headers: $as)->assertStatus(200);
        $this->assertSame(2, DB::table('audit_entries')->where('record_public_id', $id)->count());
    }

    public function test_the_pause_and_the_alerts_refuse_what_their_declarations_refuse(): void
    {
        [, $plain] = $this->person();
        [$viewerId, $viewer] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);

        foreach ([['POST', '/api/v1/checkoutState/pause', ['reason' => 'No.']], ['POST', '/api/v1/checkoutState/resume', null], ['GET', '/api/v1/checkoutAlerts', null]] as [$method, $uri, $body]) {
            $this->callOperation($method, $uri, $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
            $this->callOperation($method, $uri, $body, $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperationFromRead('POST', '/api/v1/checkoutState/pause', ['reason' => 'No.'], $viewer)->assertStatus(403)->assertJsonPath('error.permission', 'system.checkoutState.pause');
        $this->assertSame(0, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
    }

    public function test_the_alerts_list_every_public_form_together_and_each_source_at_its_own_number_naming_only_what_is_kept_as_it_is(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 4);
        $address = $this->ownAddress();
        $email = $this->ownEmail();
        $sessionId = $this->ids->next()->value;
        $this->decline(3, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($email, $address, $sessionId));
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail()));
        $this->guard()->recordResult($this->ids->next()->value, $this->checkoutAttempt($email, $address), null, true);

        $response = $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $bySource = array_column((array) $response->json('items'), null, 'source');
        $sources = array_keys($bySource);
        sort($sources);
        $this->assertSame(['address', 'allTogether', 'emailAddress', 'event'], $sources, 'The other email address and address declined once, under the number.');
        $this->assertSame($address, $bySource['address']['subject']);
        $this->assertSame(4, $bySource['address']['attempts']);
        $this->assertSame(3, $bySource['address']['declines']);
        $this->assertSame('ownNumber', $bySource['address']['threshold']);
        $this->assertNull($bySource['address']['payer']);
        $this->assertNull($bySource['emailAddress']['subject'], 'An email address is kept only as a fingerprint.');
        $this->assertSame($sessionId, $bySource['event']['subject']);
        $this->assertNull($bySource['allTogether']['subject']);
        $this->assertSame(4, $bySource['allTogether']['declines'], 'Every public decline once.');
        $this->assertSame('pauseNumber', $bySource['allTogether']['threshold']);
        $this->assertStringNotContainsString('example.org', (string) $response->getContent());

        $first = $this->callOperation('GET', '/api/v1/checkoutAlerts?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $first->json('items'));
        $next = $this->callOperation('GET', '/api/v1/checkoutAlerts?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $next->json('items'));
        $this->assertNotSame($first->json('items.0'), $next->json('items.0'));
        $this->callOperation('GET', '/api/v1/checkoutAlerts?cursor=made-up', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->travel(61)->minutes();
        $this->assertSame([], $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->json('items'), 'A source leaves the list once its declines leave the window.');
    }

    public function test_a_source_at_its_number_of_starts_is_listed(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);
        $this->settings->set(CheckoutGuardSettings::SOURCE_STARTS, 2);
        $address = $this->ownAddress();
        $this->start(new CheckoutAttempt($address));
        $this->start(new CheckoutAttempt($address));

        $items = (array) $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->assertStatus(200)->json('items');

        $this->assertCount(1, $items);
        $this->assertSame(['address', $address, 2, 0, 'ownNumber'], [$items[0]['source'], $items[0]['subject'], $items[0]['starts'], $items[0]['declines'], $items[0]['threshold']]);
    }

    public function test_a_page_of_four_alerts_of_four_payers_costs_the_statements_of_one(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 100);
        $people = $this->app->make(PersonFixture::class);
        foreach (range(1, 4) as $number) {
            $payer = $this->asAdmin(static fn (): Person => $people->person());
            $this->decline(2, fn (int $i): CheckoutAttempt => $this->payerAttempt($payer->publicId()));
        }
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/checkoutAlerts?limit='.$limit, headers: $as)->assertStatus(200);
        $page(1)()->assertJsonPath('items.0.source', 'payer');
        $one = $this->statementCount($page(1));

        $this->assertCount(4, array_unique(array_column(array_column((array) $page(4)()->json('items'), 'payer'), 'id')), 'Four alerts, each of a payer of their own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_signed_in_payer_at_their_number_is_named_to_every_caller_who_reads_the_alert(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);
        [$blindId, $blind] = $this->person();
        $this->permissions->grant($blindId, Permission::SystemCheckoutAlertView);
        $people = $this->app->make(PersonFixture::class);
        $payer = $this->asAdmin(static fn (): Person => $people->person());
        $this->permissions->see($viewerId, $payer->publicId());
        $this->decline(5, fn (int $i): CheckoutAttempt => $this->payerAttempt($payer->publicId()));

        $seen = (array) $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->assertStatus(200)->json('items');
        $unseen = (array) $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $blind)->assertStatus(200)->json('items');

        $this->assertCount(1, $seen, 'A payer\'s declines are on no public form, so only the payer is listed.');
        $this->assertSame('payer', $seen[0]['source']);
        $this->assertNull($seen[0]['subject']);
        $this->assertSame(['id' => $payer->public_id, 'name' => $payer->display_name], ApiTestCase::withoutTags($seen[0]['payer']));
        $this->assertSame(5, $seen[0]['declines']);
        $this->assertCount(1, $unseen);
        $this->assertSame(ApiTestCase::withoutTags($seen[0]['payer']), ApiTestCase::withoutTags($unseen[0]['payer']), 'Named to every caller who reads the alert, as a reference.');
    }

    public function test_while_a_pause_the_guard_made_holds_the_alerts_list_from_the_window_in_which_it_began(): void
    {
        [$viewerId, $as] = $this->person();
        $this->permissions->grant($viewerId, Permission::SystemCheckoutAlertView);
        $this->permissions->grant($viewerId, Permission::SystemCheckoutStatePause);
        $this->permissions->grant($viewerId, Permission::SystemCheckoutStateResume);
        $this->settings->set(CheckoutGuardSettings::SOURCE_DECLINES, 2);
        $this->settings->set(CheckoutGuardSettings::PAUSE_DECLINES, 4);
        $address = $this->ownAddress();
        $this->decline(4, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail(), $address));
        $this->callOperation('GET', '/api/v1/checkoutState')->assertJsonPath('state', 'paused')->assertJsonPath('pauseCause', 'declines');

        $this->travel(2)->hours();

        $items = (array) $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->assertStatus(200)->json('items');
        $bySource = array_column($items, null, 'source');
        $this->assertSame($address, $bySource['address']['subject'] ?? null, 'The address to block is still listed.');
        $this->assertSame('pauseNumber', $bySource['allTogether']['threshold']);

        $this->callOperationFromRead('POST', '/api/v1/checkoutState/resume', headers: $as)->assertStatus(200);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/checkoutAlerts', headers: $as)->json('items'), 'Resumed, the list is the window\'s again.');
    }

    /**
     * The code of the guard's refusal.
     *
     * @param  true|Refusal  $result  The guard's answer.
     */
    private function refusalCode(true|Refusal $result): string
    {
        $this->assertInstanceOf(Refusal::class, $result);

        return $result->code->value;
    }
}
