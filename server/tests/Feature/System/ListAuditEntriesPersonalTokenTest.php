<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\SignInSessionService;
use App\Support\Audit\Actor;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;

/**
 * The audit trail names the personal token a change was made with (docs/design.md AUD-1, API-18): an
 * entry's credential gives the token's id and its name, a token revoked since as well, and null for every
 * other credential; `personalTokenId` lists one token's entries alone; and the names cost the page one
 * statement however many tokens it names.
 */
final class ListAuditEntriesPersonalTokenTest extends SystemTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
    }

    public function test_an_entry_of_a_personal_tokens_call_names_the_token_and_every_other_credential_names_none(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);
        $token = $this->token('Backup script');
        $byToken = $this->write($this->tokenActor($token));
        $byBrowser = $this->write(FakeActorContext::person((string) $token->person?->public_id));
        $byLink = $this->write(new Actor(ActorOrigin::Request, ActorType::Link, CredentialType::Link, $this->ids->next()->value, scope: 'payLink', connectionAddress: '192.0.2.1', signInSessionId: $this->ids->next()->value));
        $byKey = $this->write(new Actor(ActorOrigin::Request, ActorType::IntegrationKey, CredentialType::IntegrationKey, $this->ids->next()->value, integrationKeyId: $this->ids->next()->value, connectionAddress: '192.0.2.1'));

        $this->assertSame(['type' => 'personalToken', 'scope' => 'personalToken', 'personalToken' => ['id' => $token->public_id, 'name' => 'Backup script']], $this->credentialOf($byToken, $as));
        $this->assertNull($this->credentialOf($byBrowser, $as)['personalToken']);
        $this->assertNull($this->credentialOf($byLink, $as)['personalToken']);
        $this->assertNull($this->credentialOf($byKey, $as)['personalToken']);
    }

    public function test_the_filter_lists_one_tokens_entries_alone_and_an_id_that_names_none_lists_nothing(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);
        $token = $this->token('Door script');
        $other = $this->token('Report script');
        $first = $this->write($this->tokenActor($token));
        $this->write($this->tokenActor($other));
        $second = $this->write($this->tokenActor($token));

        $listed = (array) $this->callOperation('GET', '/api/v1/auditEntries?personalTokenId='.$token->public_id.'&limit=200', headers: $as)->assertStatus(200)->json('items');

        $this->assertSame([$second->public_id, $first->public_id], array_column(array_column($listed, 'record'), 'id'));
        $this->callOperation('GET', '/api/v1/auditEntries?personalTokenId='.$this->ids->next()->value, headers: $as)
            ->assertStatus(200)->assertExactJson(['items' => [], 'nextCursor' => null, 'recordsNotFollowed' => 0]);
    }

    public function test_a_revoked_token_is_still_named_and_still_found(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);
        $token = $this->token('Old script');
        $thing = $this->write($this->tokenActor($token));
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): null => $this->app->make(PersonalTokenService::class)->revoke($token));

        $this->assertSame(['id' => $token->public_id, 'name' => 'Old script'], $this->credentialOf($thing, $as)['personalToken']);
        $this->assertCount(1, (array) $this->callOperation('GET', '/api/v1/auditEntries?personalTokenId='.$token->public_id, headers: $as)->assertStatus(200)->json('items'));
    }

    public function test_the_filter_is_refused_to_a_caller_the_trail_is_refused_to(): void
    {
        [, $plain] = $this->person([Permission::SystemSettingView]);
        [, $personal] = $this->person([Permission::SystemAuditView], TokenScope::PersonalToken);
        $token = $this->token('Any script');

        $this->callOperation('GET', '/api/v1/auditEntries?personalTokenId='.$token->public_id, headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/auditEntries?personalTokenId='.$token->public_id, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_naming_the_tokens_costs_a_page_the_same_however_many_it_names(): void
    {
        [, $as] = $this->person([Permission::SystemAuditView]);
        $one = 'changeThing'.$this->ids->next()->value;
        $many = 'changeThing'.$this->ids->next()->value;
        $this->write($this->tokenActor($this->token('Only script'), $one));
        foreach (['First', 'Second', 'Third', 'Fourth'] as $name) {
            $this->write($this->tokenActor($this->token($name.' script'), $many));
        }
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });

        $before = $count;
        $this->assertCount(1, (array) $this->callOperation('GET', '/api/v1/auditEntries?operationId='.$one, headers: $as)->assertStatus(200)->json('items'));
        $forOne = $count - $before;
        $before = $count;
        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?operationId='.$many, headers: $as)->assertStatus(200)->json('items');
        $forMany = $count - $before;

        $this->assertSame(['Fourth script', 'Third script', 'Second script', 'First script'], array_column(array_column(array_column($items, 'credential'), 'personalToken'), 'name'));
        $this->assertSame($forOne, $forMany);
    }

    /**
     * A personal token's record, for a person of its own: its sign-in session, as making one keeps it.
     * The signed token itself plays no part in what the trail names.
     *
     * @param  string  $name  What the member calls it.
     */
    private function token(string $name): SignInSession
    {
        $actors = $this->app->make(ActorContext::class);
        $person = $actors->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person(40));

        return $actors->actingAs(FakeActorContext::person($person->public_id), fn (): SignInSession => DB::transaction(function () use ($person, $name): SignInSession {
            $session = new SignInSession([
                'person_id' => $person->id,
                'type' => SignInSessionType::PersonalToken,
                'name' => $name,
                'device' => SignInSessionService::PERSONAL_TOKEN_DEVICE,
                'made_from_address' => '203.0.113.7',
                'expires_at' => CarbonImmutable::instance($this->app->make(ClockInterface::class)->now())->addDay(),
            ]);
            $session->save();
            $session->setRelation('person', $person);

            return $session;
        }));
    }

    /**
     * Its person acting with a personal token, as a call with it records.
     *
     * @param  SignInSession  $token  The token's session.
     * @param  string  $operationId  The operation it called.
     */
    private function tokenActor(SignInSession $token, string $operationId = 'changeThing'): Actor
    {
        return new Actor(
            ActorOrigin::Request,
            ActorType::Person,
            CredentialType::PersonalToken,
            $this->ids->next()->value,
            personId: (string) $token->person?->public_id,
            scope: TokenScope::PersonalToken->value,
            operationId: $operationId,
            connectionAddress: '192.0.2.1',
            signInSessionId: $token->public_id,
        );
    }

    /**
     * A record made by an actor, which its one entry records.
     *
     * @param  Actor  $actor  Who made it.
     */
    private function write(Actor $actor): AuditedThing
    {
        return $this->app->make(ActorContext::class)->actingAs($actor, fn (): AuditedThing => DB::transaction(
            fn (): AuditedThing => Things::create(['name' => 'made '.$this->ids->next()->value]),
        ));
    }

    /**
     * The credential of the entry that made a record, as the trail answers it.
     *
     * @param  AuditedThing  $thing  The record.
     * @param  array<string, string>  $as  The caller's header.
     * @return array<string, mixed>
     */
    private function credentialOf(AuditedThing $thing, array $as): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?recordType='.$thing->auditRecordType().'&recordId='.$thing->public_id, headers: $as)->assertStatus(200)->json('items');
        $this->assertCount(1, $items);

        /** @var array<string, mixed> */
        return $items[0]['credential'];
    }
}
