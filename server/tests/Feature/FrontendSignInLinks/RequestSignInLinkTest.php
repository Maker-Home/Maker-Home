<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\People\NewPerson;
use App\Support\SignInPages\SignInPagesNotices;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The operation requestSignInLink (docs/design.md SEC-16, SEC-20, R271): a link is asked for an address
 * typed and answered 202 with no body, not to be stored; the link a worker sends lands on the frontend
 * that asked, at its page for links on its own origin; an address that is not one, a type that is not
 * one and a field the operation does not declare are refused before anything is pushed; a key
 * without the mark asks for nothing; and an address an unclaimed record the move brought holds is
 * answered as one nobody has, while the worker sends that record the invitation to claim it.
 */
final class RequestSignInLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_is_asked_answered_as_declared_and_lands_on_the_frontend(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);

        $response = $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn']);

        $response->assertStatus(202);
        $this->assertSame('', $response->getContent());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNull($response->headers->get(FirstPartyCall::HANDLE_HEADER), 'A request that leaves nothing in a new browser\'s session keeps none.');
        $this->assertSame(1, $this->waitingJobs());
        $this->workQueue();
        $sent = $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address);
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith($this->frontend->origin.'/signIn/link?secret=', (string) ($sent[0]->secrets['link'] ?? ''));
    }

    public function test_a_reset_link_is_asked_by_its_type_and_lands_on_the_frontend(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);

        $this->pass('linkRequests', ['address' => $address, 'type' => 'passwordReset'])->assertStatus(202);
        $this->workQueue();

        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_LINK, $address));
        $sent = $this->notifier->to(SignInPagesNotices::RESET_LINK, $address);
        $this->assertCount(1, $sent);
        $this->assertStringStartsWith($this->frontend->origin.'/signIn/link?secret=', (string) ($sent[0]->secrets['link'] ?? ''));
    }

    public function test_an_address_that_is_not_one_a_type_that_is_not_one_and_an_undeclared_field_are_refused_and_nothing_is_pushed(): void
    {
        $address = $this->addressOf($this->people->withSignIn());

        $this->pass('linkRequests', ['address' => 'not an address', 'type' => 'signIn'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['address']]]);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'setUp'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->pass('linkRequests', ['address' => $address])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn', 'landsAt' => 'https://elsewhere.example.org/signIn/link'])
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['landsAt']]]);

        $this->assertSame(0, $this->waitingJobs());
    }

    public function test_a_frontends_key_without_the_mark_asks_for_nothing(): void
    {
        $unmarked = $this->app->make(IntegrationKeyService::class)->make('Unmarked', [Permission::SystemCallerAddressState], null, null, $this->people->person()->publicId());
        $address = $this->addressOf($this->people->withSignIn());
        $sessions = DB::table('sessions')->count();

        $this->pass('linkRequests', ['address' => $address, 'type' => 'signIn'], more: [KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text()])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');

        $this->assertSame(0, $this->waitingJobs());
        $this->assertSame($sessions, DB::table('sessions')->count());
    }

    public function test_an_unclaimed_records_address_is_answered_as_one_nobody_has_and_its_record_is_invited_to_claim(): void
    {
        $address = 'brought-'.Str::lower(Str::random(10)).'@example.org';
        $brought = DB::transaction(fn (): Person => $this->app->make(PersonRecords::class)->create(new NewPerson('Sample Brought '.Str::random(6), email: $address, emailConfirmed: true)));
        DB::transaction(static function () use ($brought): void {
            $source = new PluginRecord(['name' => 'Source'.Str::random(8), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.Str::random(10), 'person_id' => $brought->id]))->save();
        });
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $brought);
        $answers = [];
        foreach ([$address, 'nobody-'.Str::lower(Str::random(10)).'@example.org'] as $typed) {
            $before = $this->waitingJobs();
            $response = $this->pass('linkRequests', ['address' => $typed, 'type' => 'signIn']);
            $answers[] = [$response->getStatusCode(), $response->getContent(), $response->headers->get('Cache-Control'), $response->headers->get(FirstPartyCall::HANDLE_HEADER), $this->waitingJobs() - $before];
        }

        $this->assertSame([202, '', 'no-store', null, 1], $answers[0]);
        $this->assertSame($answers[0], $answers[1]);
        $this->workQueue();
        $this->assertCount(1, $this->notifier->to(SignInPagesNotices::CLAIM_LINK, $address));
        $this->assertCount(1, $this->notifier->sent, 'Nothing goes to the address nobody has.');
    }
}
