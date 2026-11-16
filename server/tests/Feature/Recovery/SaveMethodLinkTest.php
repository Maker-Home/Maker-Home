<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\Suspensions;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\Permission;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Jobs\Recovery\SendMethodRequestReminder;
use App\Jobs\Recovery\SendMethodSavedNotice;
use App\Models\Memberships\Membership;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Models\SignIn\SinglePurposeLink;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\MethodRequestAnswers;
use App\Services\Recovery\MethodRequests;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationTarget;
use App\Support\Refusal;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Seams\FakeCheckoutGuard;
use Tests\Support\TableText;

/**
 * The link by which a person asked saves a card (docs/design.md PAY-49, D130, D227, SEC-32, R568): each
 * message to a person with no saved method carries a link of its own, kept secret, and a person with one is
 * sent the Payments page; the link's token starts one checkout that saves a method for the request's
 * person, public and counted by its link, and reaches nothing else; it stops once a method is saved, when
 * it runs out, for a person suspended, and for one whose memberships are all canceled or ended; a merge
 * keeps it for the record kept; the person asked is told once a method is saved; an admin sends the
 * message again; and the list says where each request stands, in a fixed number of statements.
 */
final class SaveMethodLinkTest extends CheckoutsTestCase
{
    private InstalledPlugin $plugin;

    /** How many statements have run since the counter was set up. */
    private int $statements = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = $this->fakePlugin();
        DB::listen(function (): void {
            $this->statements++;
        });
    }

    public function test_a_step_carries_a_link_kept_secret_and_a_person_with_a_saved_method_is_sent_the_payments_page(): void
    {
        $log = $this->recordedLog();
        $asked = $this->people->person();
        $holder = $this->people->person();
        $this->savedFake($holder, $this->plugin);
        $this->travel(1)->seconds();
        $request = $this->ask($asked);
        $held = $this->ask($holder);

        $this->runSteps();

        $sent = $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $asked);
        $this->assertCount(1, $sent);
        $address = $sent[0]->secrets['address'] ?? '';
        $this->assertMatchesRegularExpression('#/saveCard\?link=[A-Za-z0-9_-]{40,}$#', $address);
        $this->assertSame('You do not need to sign in. The link works for 30 days.', $sent[0]->parameters['how']);
        $secret = $this->secretOf($address);
        $this->assertFalse(TableText::anyHolds(['jobs', 'audit_entries', 'hook_outbox', 'single_purpose_links'], $secret), 'The secret is kept nowhere.');
        $this->assertStringNotContainsString($secret, json_encode($log->entries(), JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->stored(SinglePurposeLink::class)->where('subject', $request->public_id)->count());
        $other = $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $holder);
        $this->assertCount(1, $other);
        $this->assertStringEndsWith('/portal/payments', $other[0]->secrets['address'] ?? '');
        $this->assertSame('You will be asked to sign in.', $other[0]->parameters['how']);
        $this->assertSame(0, $this->stored(SinglePurposeLink::class)->where('subject', $held->public_id)->count(), 'No link is made for a person who holds a method.');
    }

    public function test_the_token_starts_one_public_checkout_for_the_request_s_person_and_reaches_nothing_else(): void
    {
        $guard = new FakeCheckoutGuard;
        $this->app->instance(CheckoutGuard::class, $guard);
        $person = $this->people->person();
        $request = $this->ask($person);
        $exchanged = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $this->linkFor($request)])->assertStatus(201)
            ->assertJsonPath('type', 'saveMethod')->assertJsonPath('recordId', $request->public_id);
        $token = ['Authorization' => 'Bearer '.$exchanged->json('token')];

        $started = $this->press($token)->assertStatus(201)->assertJsonPath('checkout.amount.amount', 0)->assertJsonPath('checkout.savesMethod', true)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame($person->id, $this->checkoutOf((string) $started->json('checkout.id'))->person_id);
        $attempt = end($guard->attempts);
        $this->assertNotFalse($attempt);
        $this->assertNull($attempt->payerPersonId, 'It is a public checkout, never counted as a signed-in payer.');
        $this->assertNotNull($attempt->linkId, 'It carries the link.');
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/paymentMethodSaves', ['pluginId' => $this->plugin->id->value], $token)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/checkouts', ['invoiceIds' => [$this->unknownId()->value], 'pluginId' => $this->plugin->id->value], $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/account', null, $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/paymentMethods', null, $token)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/methodRequests', null, $token)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/methodRequests/current/checkouts', ['pluginId' => $this->plugin->id->value, 'extra' => 1], $token)->assertStatus(400);
        $this->press([])->assertStatus(401);
    }

    public function test_once_a_method_is_saved_the_request_is_saved_its_links_and_token_are_refused_and_a_later_checkout_saves_nothing(): void
    {
        $person = $this->people->person();
        $request = $this->ask($person);
        $secret = $this->linkFor($request);
        $token = $this->exchanged($secret);
        $first = $this->press($token)->assertStatus(201);
        $second = $this->press($token)->assertStatus(201);

        $this->complete((string) $first->json('checkout.id'), (string) $first->json('secret'))->assertStatus(202);
        $this->work();
        $saved = $this->app->make(PaymentMethods::class)->savedFor($person);
        $this->assertInstanceOf(PaymentMethod::class, $saved);
        $this->complete((string) $second->json('checkout.id'), (string) $second->json('secret'));
        $this->work();

        $this->assertSame($saved->id, $this->app->make(PaymentMethods::class)->savedFor($person)?->id, 'A checkout completed after a method was saved saves nothing.');
        $this->assertSame(1, $this->stored(PaymentMethod::class)->where('person_id', $person->id)->whereNotNull('saved_at')->whereNull('ended_at')->count());
        $this->assertSame('saved', $this->app->make(MethodRequests::class)->stateOf($request)->value);
        $this->press($token)->assertStatus(401);
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
        $this->assertInstanceOf(Refusal::class, $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::SaveMethod, $request->public_id), 'No new link is made for a request answered.');
    }

    public function test_a_paused_checkout_and_one_held_over_its_limit_hold_the_press_back(): void
    {
        $guard = new FakeCheckoutGuard;
        $this->app->instance(CheckoutGuard::class, $guard);
        $token = $this->exchanged($this->linkFor($this->ask($this->people->person())));

        $guard->pause();
        $this->press($token)->assertStatus(503)->assertJsonPath('error.code', 'checkoutPaused');
        $guard->holdOverLimit();
        $this->press($token)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_link_past_its_time_or_for_a_person_suspended_is_refused_and_after_a_merge_it_works_for_the_record_kept(): void
    {
        $late = $this->linkFor($this->ask($this->people->person()));
        $this->travel($this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::SaveMethod)) + 60)->seconds();
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $late])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');

        $suspended = $this->people->person();
        $link = $this->linkFor($this->ask($suspended));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($suspended, 'A test.', $this->people->person()));
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $link])->assertStatus(401);

        $kept = $this->people->person();
        $merged = $this->people->person();
        $request = $this->ask($merged);
        $secret = $this->linkFor($request);
        $this->assertInstanceOf(Person::class, DB::transaction(fn (): mixed => $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept)));
        $started = $this->press($this->exchanged($secret))->assertStatus(201);
        $this->assertSame($kept->id, $this->checkoutOf((string) $started->json('checkout.id'))->person_id);
    }

    public function test_a_person_whose_memberships_are_all_canceled_is_sent_nothing_and_their_link_stops(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $this->assertInstanceOf(Person::class, $payer);
        $request = $this->ask($payer);
        $secret = $this->linkFor($request);

        $canceled = DB::transaction(fn (): mixed => $this->app->make(Memberships::class)->cancel($this->stored(Membership::class)->whereKey($membership->id)->sole(), $payer));
        $this->assertInstanceOf(Membership::class, $canceled);
        $this->runSteps();

        $this->assertSame([], $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $payer), 'A canceled membership is never charged again, so no card is asked for it.');
        $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_the_person_asked_is_told_once_a_method_is_saved_with_its_digits_and_nobody_else_is(): void
    {
        $asked = $this->people->person();
        $request = $this->ask($asked);
        $started = $this->press($this->exchanged($this->linkFor($request)))->assertStatus(201);
        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(202);
        $this->work();
        $stranger = $this->people->person();
        $this->savedFake($stranger, $this->plugin);

        $this->runQueued(SendMethodSavedNotice::class);

        $told = $this->sentTo(RecoveryNotices::METHOD_SAVED, $asked);
        $this->assertCount(1, $told);
        $method = $this->app->make(PaymentMethods::class)->savedFor($asked);
        $this->assertInstanceOf(PaymentMethod::class, $method);
        $this->assertSame($method->last_four === null ? 'payment method' : 'card ending '.$method->last_four, $told[0]->parameters['method']);
        $this->assertStringEndsWith('/portal/payments', $told[0]->parameters['address']);
        $this->assertSame([], $this->sentTo(RecoveryNotices::METHOD_SAVED, $stranger), 'A person never asked is not told.');
    }

    public function test_a_reminder_sends_one_message_with_a_new_link_a_repeat_sends_none_and_a_saved_request_sends_none(): void
    {
        [, $admin] = $this->signedIn([Permission::MoneyRecoveryManage, Permission::MembersPersonView, Permission::MoneyPaymentView]);
        $person = $this->people->person();
        $request = $this->ask($person);
        $headers = [...$admin, 'Idempotency-Key' => 'remind-'.$this->unknownId()->value];
        $this->freshKeyForEachWrite = false;

        $this->callOperation('POST', '/api/v1/methodRequests/'.$request->public_id.'/reminders', null, $headers)->assertStatus(202)->assertJsonPath('id', $request->public_id)->assertJsonPath('state', 'pending')->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('POST', '/api/v1/methodRequests/'.$request->public_id.'/reminders', null, $headers)->assertStatus(202);
        $this->runQueued(SendMethodRequestReminder::class);

        $sent = $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $person);
        $this->assertCount(1, $sent, 'A repeat under its key sends nothing more.');
        $this->assertStringContainsString('/saveCard?link=', $sent[0]->secrets['address'] ?? '');
        $this->assertSame(1, $this->stored(SinglePurposeLink::class)->where('subject', $request->public_id)->count());

        $this->savedFake($person, $this->plugin);
        $this->callOperation('POST', '/api/v1/methodRequests/'.$request->public_id.'/reminders', null, [...$admin, 'Idempotency-Key' => 'remind-'.$this->unknownId()->value])->assertStatus(202)->assertJsonPath('state', 'saved');
        $this->runQueued(SendMethodRequestReminder::class);
        $this->assertCount(1, $this->sentTo(RecoveryNotices::METHOD_REQUESTED, $person), 'A saved request sends nothing.');
        [, $member] = $this->signedIn();
        $this->callOperation('POST', '/api/v1/methodRequests/'.$request->public_id.'/reminders', null, [...$member, 'Idempotency-Key' => 'remind-'.$this->unknownId()->value])->assertStatus(403);
        $this->callOperation('POST', '/api/v1/methodRequests/'.$this->unknownId()->value.'/reminders', null, [...$admin, 'Idempotency-Key' => 'remind-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/methodRequests/'.$request->public_id.'/reminders', null, $admin)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
    }

    public function test_the_list_filters_by_state_and_reason_and_says_when_a_link_was_opened_in_a_fixed_number_of_statements(): void
    {
        $reason = RecoveryMethodRequestReason::LegacySubscriber;
        $opened = $this->ask($this->people->person(), $reason);
        $this->exchanged($this->linkFor($opened));
        $saver = $this->people->person();
        $saved = $this->ask($saver, $reason);
        $this->savedFake($saver, $this->plugin);
        [, $admin] = $this->signedIn([Permission::MoneyRecoveryList, Permission::MembersPersonView, Permission::MoneyPaymentView]);

        $pending = $this->items('/api/v1/methodRequests?state=pending&reason=legacySubscriber&limit=200', $admin);
        $this->assertArrayHasKey($opened->public_id, $pending);
        $this->assertArrayNotHasKey($saved->public_id, $pending);
        $this->assertNotNull($pending[$opened->public_id]['linkOpenedAt']);
        $this->assertNotNull($pending[$opened->public_id]['linkExpiresAt']);
        $this->assertSame('pending', $pending[$opened->public_id]['state']);
        $done = $this->items('/api/v1/methodRequests?state=saved&reason=legacySubscriber&limit=200', $admin);
        $this->assertArrayHasKey($saved->public_id, $done);
        $this->assertSame(['state' => 'saved', 'linkOpenedAt' => null, 'linkExpiresAt' => null], array_intersect_key($done[$saved->public_id], array_flip(['state', 'linkOpenedAt', 'linkExpiresAt'])));
        $this->callOperation('GET', '/api/v1/methodRequests?state=other', null, $admin)->assertStatus(400);

        $few = $this->statementsOf($reason);
        foreach ([1, 2, 3] as $more) {
            $this->exchanged($this->linkFor($this->ask($this->people->person(), $reason)));
        }
        $this->assertSame($few, $this->statementsOf($reason), 'More requests cost no more statements.');
    }

    /**
     * Ask a person to save a method, as the operation does.
     *
     * @param  Person  $person  Who.
     * @param  RecoveryMethodRequestReason  $reason  Why.
     */
    private function ask(Person $person, RecoveryMethodRequestReason $reason = RecoveryMethodRequestReason::CardNotTakenOver): MethodRequest
    {
        $made = DB::transaction(fn (): array => $this->app->make(MethodRequests::class)->start([$person], $reason, null));
        $this->assertInstanceOf(MethodRequest::class, $made[0]);

        return $made[0];
    }

    /**
     * A request's link, made as its messages make it.
     *
     * @param  MethodRequest  $request  The request.
     */
    private function linkFor(MethodRequest $request): string
    {
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::SaveMethod, $request->public_id);
        if ($secret instanceof Refusal) {
            $this->fail('The link was refused: '.$secret->devMessage);
        }

        return $secret;
    }

    /**
     * The header of the token a link's secret is exchanged for, through the operation.
     *
     * @param  string  $secret  The secret.
     * @return array<string, string>
     */
    private function exchanged(string $secret): array
    {
        $response = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201);

        return ['Authorization' => 'Bearer '.$response->json('token')];
    }

    /**
     * Press "Save a card" with a token, through the operation.
     *
     * @param  array<string, string>  $token  The token's header.
     * @return TestResponse<Response>
     */
    private function press(array $token): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/methodRequests/current/checkouts', ['pluginId' => $this->plugin->id->value], $token);
    }

    /**
     * A link's secret out of the address a message carries.
     *
     * @param  string  $address  The address.
     */
    private function secretOf(string $address): string
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

        return is_string($query['link'] ?? null) ? $query['link'] : '';
    }

    /**
     * Run the job that sends the steps that are due, as the scheduler does.
     */
    private function runSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), fn (): mixed => $this->app->call([new SendDueSequenceSteps, 'handle']));
    }

    /**
     * Run each waiting job of one class, on whatever queue, as a worker does.
     *
     * @param  class-string  $class  The job's class.
     */
    private function runQueued(string $class): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%'.str_replace('\\', '\\\\\\\\', $class).'%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = unserialize((string) ($payload['data']['command'] ?? ''));
            DB::table('jobs')->where('id', $row->id)->delete();
            $handle = [$command, 'handle'];
            $this->assertIsCallable($handle);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), fn (): mixed => $this->app->call($handle));
        }
    }

    /**
     * What the notifier was handed for one person under one notice.
     *
     * @param  string  $key  The notice.
     * @param  Person  $person  The person.
     * @return list<NotificationTarget>
     */
    private function sentTo(string $key, Person $person): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['target']->recipient->person?->id === $person->id) {
                $found[] = $sent['target'];
            }
        }

        return $found;
    }

    /**
     * The items of a page of the list, by the request's id.
     *
     * @param  string  $uri  The list's address.
     * @param  array<string, string>  $headers  Who calls.
     * @return array<string, array<string, mixed>>
     */
    private function items(string $uri, array $headers): array
    {
        $items = [];
        foreach ((array) $this->callOperation('GET', $uri, null, $headers)->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * How many statements reading the requests of one reason, with their people, their state and their
     * links, costs: the list's own reads, before the answer writer cuts each person's fields.
     *
     * @param  RecoveryMethodRequestReason  $reason  The reason.
     */
    private function statementsOf(RecoveryMethodRequestReason $reason): int
    {
        $before = $this->statements;
        $answers = $this->app->make(MethodRequestAnswers::class)->of($this->app->make(MethodRequests::class)->listed(null, $reason));
        $this->assertNotSame([], $answers);

        return $this->statements - $before;
    }
}
