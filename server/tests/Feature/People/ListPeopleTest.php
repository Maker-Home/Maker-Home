<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialKind;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Tests\Support\Permissions\FixedKeyPermissions;

/**
 * listPeople (docs/design.md ADM-1, API-5, SEC-10): the roll, searched, filtered and sorted only on the
 * fields it declares and only on fields the caller may see for everyone, each person carrying the
 * fields the caller may see for them, paged by cursor.
 */
final class ListPeopleTest extends PeopleOperationsTestCase
{
    public function test_a_search_finds_people_by_words_of_their_name_or_their_email_address(): void
    {
        $as = $this->signedIn($this->staff(Level::View));
        $word = 'Zq'.$this->unknownId();
        $named = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Sample {$word} Reader"));
        $mailed = $this->person();
        $this->callOperation('PATCH', '/api/v1/people/'.$mailed->public_id, ['email' => strtolower($word).'@example.org'], $this->signedIn($mailed))->assertStatus(200);

        $found = $this->callOperation('GET', '/api/v1/people?search='.urlencode("{$word} reader"), headers: $as)->assertStatus(200);
        $both = $this->callOperation('GET', '/api/v1/people?search='.urlencode($word), headers: $as)->assertStatus(200);

        $this->assertSame([$named->public_id], $found->json('items.*.id'));
        $this->assertEqualsCanonicalizing([$named->public_id, $mailed->public_id], $both->json('items.*.id'));
        $this->assertArrayHasKey('email', (array) $found->json('items.0'));
    }

    public function test_a_search_treats_wildcards_as_text(): void
    {
        $as = $this->signedIn($this->staff(Level::View));
        $word = $this->unknownId();
        $this->asSomeone(fn (): Person => $this->fixture->person(30, "Percent {$word}"));

        $this->callOperation('GET', '/api/v1/people?search='.urlencode('%_'), headers: $as)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_the_filters_keep_whom_they_name(): void
    {
        $as = $this->signedIn($this->staff(Level::View));
        $word = 'Zq'.$this->unknownId();
        $plain = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Plain {$word}"));
        $signsIn = $this->asSomeone(function () use ($word): Person {
            $person = $this->fixture->withSignIn();
            $this->app->make(PersonRecords::class)->correctName($person, "Signs {$word}");

            return $person;
        });
        $suspended = $this->asSomeone(fn (): Person => $this->fixture->person(30, "Suspended {$word}"));
        $this->asSomeone(fn (): Suspension|Refusal => $this->app->make(Suspensions::class)->suspend($suspended, 'For the test.', $plain));
        $search = '/api/v1/people?search='.urlencode($word);

        $this->assertSame([$signsIn->public_id], $this->callOperation('GET', $search.'&hasSignIn=true', headers: $as)->assertStatus(200)->json('items.*.id'));
        $this->assertEqualsCanonicalizing([$plain->public_id, $suspended->public_id], $this->callOperation('GET', $search.'&hasSignIn=false', headers: $as)->json('items.*.id'));
        $this->assertSame([$suspended->public_id], $this->callOperation('GET', $search.'&suspended=true', headers: $as)->json('items.*.id'));
        $this->assertSame([], $this->callOperation('GET', $search.'&hasChatAccount=true', headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame([$suspended->public_id], $this->callOperation('GET', $search.'&standing=suspended', headers: $as)->assertStatus(200)->json('items.*.id'));
        $this->assertSame([], $this->callOperation('GET', $search.'&planId='.$this->unknownId(), headers: $as)->assertStatus(200)->json('items'));
    }

    public function test_the_list_is_sorted_and_paged_by_cursor(): void
    {
        $as = $this->signedIn($this->staff(Level::View));
        $word = 'Zq'.$this->unknownId();
        $made = [];
        foreach (['Cy', 'Ab', 'Bo'] as $first) {
            $made[$first] = $this->asSomeone(fn (): Person => $this->fixture->person(30, "{$first} {$word}"));
        }
        $search = '/api/v1/people?search='.urlencode($word);

        $first = $this->callOperation('GET', $search.'&limit=2', headers: $as)->assertStatus(200);
        $second = $this->callOperation('GET', $search.'&limit=2&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $backwards = $this->callOperation('GET', $search.'&sort=-name', headers: $as)->assertStatus(200);
        $newest = $this->callOperation('GET', $search.'&sort=-createdAt', headers: $as)->assertStatus(200);

        $this->assertSame([$made['Ab']->public_id, $made['Bo']->public_id], $first->json('items.*.id'));
        $this->assertSame([$made['Cy']->public_id], $second->json('items.*.id'));
        $this->assertNull($second->json('nextCursor'));
        $this->assertSame([$made['Cy']->public_id, $made['Bo']->public_id, $made['Ab']->public_id], $backwards->json('items.*.id'));
        $this->assertSame([$made['Bo']->public_id, $made['Ab']->public_id, $made['Cy']->public_id], $newest->json('items.*.id'));
        $this->callOperation('GET', $search.'&cursor=notacursor', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_filter_or_an_order_on_a_field_the_caller_may_not_see_is_refused_naming_the_permission(): void
    {
        [$narrow, $listOnly] = $this->keysHolding([Permission::MembersPersonList, Permission::MembersPersonView], [Permission::MembersPersonList]);

        $this->callOperation('GET', '/api/v1/people?standing=good', headers: $narrow)->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.membership.view'));
        $this->callOperation('GET', '/api/v1/people?suspended=false', headers: $narrow)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/people?hasSignIn=true&sort=-createdAt&limit=1', headers: $narrow)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $listOnly)->assertStatus(403)
            ->assertJsonPath('error.devMessage', fn (string $message): bool => str_contains($message, 'members.person.view'));
    }

    public function test_a_member_may_not_list_the_roll_and_an_undeclared_field_is_refused(): void
    {
        $member = $this->signedIn($this->person());
        $as = $this->signedIn($this->staff(Level::View));

        $this->callOperation('GET', '/api/v1/people', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people?colour=red', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperation('GET', '/api/v1/people?search=a', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
    }

    /**
     * The headers of integration keys calling alone, each given exactly some permissions.
     *
     * @param  list<Permission>  ...$held  What each key holds.
     * @return list<array<string, string>>
     */
    private function keysHolding(array ...$held): array
    {
        $given = [];
        $headers = [];
        foreach ($held as $permissions) {
            $keyId = $this->ids->next();
            $given[$keyId->value] = $permissions;
            $token = $this->ids->next()->value;
            $this->callers->accept($token, new Caller(CredentialKind::IntegrationKey, integrationKeyId: $keyId));
            $headers[] = ['Authorization' => 'Bearer '.$token];
        }
        $this->app->instance(KeyPermissions::class, new FixedKeyPermissions($given));
        $this->app->forgetInstance(PermissionFunction::class);
        $this->app->forgetInstance(PermissionAnswer::class);

        return $headers;
    }
}
