<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The eight operations whose scope moves with their resource (docs/design.md API-18, PRM-1): a token narrowed
 * to an area reaches an operation by the area of the permission it asks, so plans and items, whose
 * permissions are of members, are reached by a token narrowed to Members and no longer by one narrowed to
 * Money, and a document's signing, whose permissions are of messages, by a token narrowed to Messages and no
 * longer by one narrowed to Members. Each token carries the admin work, and its person holds every permission
 * the eight ask, so the scope alone tells them apart: the token refused is answered `scopeExcludes`, and the
 * one let through goes on to the record, which here does not exist. That no other operation leaves or enters a
 * narrowed token's reach is {@see NarrowedTokenAuthorizationTest}'s, over every operation and every entry of the choice.
 */
final class NarrowedTokenMovesTest extends MembershipsTestCase
{
    /** @var list<Permission> Every permission the eight operations ask. */
    private const array HELD = [Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::MembersItemCreate, Permission::MembersItemEdit, Permission::MessagesDocumentSigningEdit, Permission::MessagesDocumentSigningDelete];

    public function test_plans_and_items_are_reached_by_a_token_narrowed_to_members_and_not_by_one_narrowed_to_money(): void
    {
        $person = $this->holder();
        $money = $this->token($person, TokenScope::MoneyChange);
        $members = $this->token($person, TokenScope::MembersChange);

        foreach ($this->plansAndItems() as $operation => $call) {
            $call($money)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $reached = $call($members);
            $this->assertNotSame(403, $reached->getStatusCode(), $operation.' passes the scope and the permission.');
            $this->assertContains($reached->json('error.code'), ['notFound', 'invalidArgument'], $operation.' goes on to its record or its body.');
        }
    }

    public function test_a_documents_signing_is_reached_by_a_token_narrowed_to_messages_and_not_by_one_narrowed_to_members(): void
    {
        $person = $this->holder();
        $members = $this->token($person, TokenScope::MembersChange);
        $messages = $this->token($person, TokenScope::MessagesChange);
        $path = '/api/v1/documents/'.$this->unknownId()->value.'/signing';

        foreach (['PUT', 'DELETE'] as $method) {
            $this->callOperation($method, $path, [], [...$members, 'If-Match' => '"any"'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $this->callOperation($method, $path, [], [...$messages, 'If-Match' => '"any"'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }

    /**
     * The six operations of plans and items, each called on a record that does not exist or with an empty
     * body.
     *
     * @return array<string, \Closure(array<string, string>): TestResponse<Response>> Each operation's call, by its id, given the caller's headers.
     */
    private function plansAndItems(): array
    {
        $plan = '/api/v1/plans/'.$this->unknownId()->value;
        $item = '/api/v1/items/'.$this->unknownId()->value;
        $key = fn (): string => 'moves-'.$this->unknownId()->value;

        return [
            'createPlan' => fn (array $as): TestResponse => $this->callOperation('POST', '/api/v1/plans', [], [...$as, 'Idempotency-Key' => $key()]),
            'changePlan' => fn (array $as): TestResponse => $this->callOperation('PATCH', $plan, [], [...$as, 'If-Match' => '"any"']),
            'createItem' => fn (array $as): TestResponse => $this->callOperation('POST', '/api/v1/items', [], [...$as, 'Idempotency-Key' => $key()]),
            'changeItem' => fn (array $as): TestResponse => $this->callOperation('PATCH', $item, [], [...$as, 'If-Match' => '"any"']),
            'addItemPicture' => fn (array $as): TestResponse => $this->callOperation('POST', $item.'/pictures', [], [...$as, 'Idempotency-Key' => $key()]),
            'removeItemPicture' => fn (array $as): TestResponse => $this->callOperation('DELETE', $item.'/pictures/'.$this->unknownId()->value, [], $as),
        ];
    }

    /**
     * A person with a second factor set up who holds every permission the eight operations ask.
     */
    private function holder(): Person
    {
        [$person] = $this->signedIn(self::HELD);

        return $person;
    }

    /**
     * The headers of a personal token of the person's, narrowed to one area's changes, with the admin work.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The area's scope of changes.
     * @return array<string, string>
     */
    private function token(Person $person, TokenScope $scope): array
    {
        return $this->callers->withPersonalToken($person, [$scope, TokenScope::RolePowers])['headers'];
    }
}
