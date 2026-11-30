<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Contracts\People\ChildrenAwaitingSignIn;
use App\Contracts\People\PlanChildren;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\AccessCards\AccessCard;
use App\Services\AccessCards\AccessCards;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessCards\ScriptedChildrenAwaitingSignIn;

/**
 * The operations of the access cards (docs/design.md ACC-6, ACC-18, D195, D273, NTF-9, AUD-3, SEC-10,
 * SEC-59, PRM-3, PRM-14): an admin who holds assigning assigns a card to a person behind a recent
 * reauthentication, and the person is told; a repeat for the same person answers the card as it stands;
 * a card assigned to another person is refused in words that do not say to whom; a card named as replaced
 * is unassigned in the same step; a child who has never signed in is given none. Nobody assigns a card to
 * themselves, and no key or personal token assigns one. A person lists their own cards and unassigns their
 * own, and an admin lists and unassigns anyone's, behind a recent reauthentication. A person or a card the
 * caller may not see is answered as an id that names nobody.
 */
final class AccessCardOperationsTest extends AccessCardsTestCase
{
    public function test_an_admin_assigns_a_card_and_the_person_is_told_and_the_trail_says_who(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $number = $this->newNumber();

        $response = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number], $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('name', 'Card')->assertJsonPath('personId', $person->public_id)->assertJsonPath('unassignedAt', null);
        $this->assertSame(['id', 'etag', 'personId', 'name', 'assignedAt', 'unassignedAt', 'assignedBy', 'assignedByIntegrationKey'], array_keys((array) $response->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($number, (string) $response->getContent(), 'The answer never holds the number.');
        $stored = $this->stored(AccessCard::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, 'Card', null], [$stored->person_id, $stored->name, $stored->unassigned_at]);
        $this->assertSame([['personId' => $person->public_id, 'accessCardId' => $stored->public_id]], $this->announced(HookName::AccessCardAssigned));
        $entry = DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin['person']->public_id, 'assignAccessCard', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
        $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber(), 'name' => 'Spare card'], $admin['headers'])
            ->assertStatus(201)->assertJsonPath('name', 'Spare card');
        $this->assertSame(2, $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('unassigned_at')->count(), 'A second card unassigns no other (D195).');
    }

    public function test_a_repeat_for_the_same_person_answers_the_card_as_it_stands_and_assigns_once(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $body = ['number' => $this->newNumber(), 'name' => 'Sample card'];

        $first = $this->callOperation('POST', $this->cardsOf($person), $body, $admin['headers']);
        $second = $this->callOperation('POST', $this->cardsOf($person), [...$body, 'name' => 'Another name'], $admin['headers']);

        $first->assertStatus(201);
        $this->assertSame([201, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
        $this->assertCount(1, $this->announced(HookName::AccessCardAssigned));
    }

    public function test_a_card_assigned_to_another_person_is_refused_without_saying_to_whom(): void
    {
        $admin = $this->cardAdmin();
        $holder = $this->people->person(name: 'Sample Holder Person');
        $number = $this->newNumber();
        $card = $this->cardOf($holder, $number);
        $other = $this->people->person();

        $refused = $this->callOperation('POST', $this->cardsOf($other), ['number' => $number], $admin['headers']);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'accessCardTaken')->assertJsonPath('error.message', 'This card is assigned already. Unassign it first, or use another card.');
        $this->assertStringNotContainsString('Sample Holder Person', (string) $refused->getContent());
        $this->assertStringNotContainsString($holder->public_id, (string) $refused->getContent());
        $this->assertStringNotContainsString($card->public_id, (string) $refused->getContent());
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $other->id)->count());
        $this->app->make(AccessCards::class)->unassign($card);
        $this->callOperation('POST', $this->cardsOf($other), ['number' => $number], $admin['headers'])->assertStatus(201);
        $this->assertSame(2, $this->stored(AccessCard::class)->whereIn('person_id', [$holder->id, $other->id])->count(), 'A card handed back and assigned again is a new row.');
    }

    public function test_a_replacement_unassigns_the_card_it_names_in_the_same_step_and_tells_the_person_of_both(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $lost = $this->cardOf($person);
        $kept = $this->cardOf($person);

        $response = $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber(), 'replacementFor' => $lost->public_id], $admin['headers']);

        $response->assertStatus(201);
        $this->assertNotNull($this->stored(AccessCard::class)->whereKey($lost->id)->value('unassigned_at'));
        $this->assertNull($this->stored(AccessCard::class)->whereKey($kept->id)->value('unassigned_at'), 'Only the card named is replaced.');
        $this->assertSame([['personId' => $person->public_id, 'accessCardId' => $lost->public_id]], $this->announced(HookName::AccessCardUnassigned));
        $this->assertSame($response->json('id'), $this->announced(HookName::AccessCardAssigned)[2]['accessCardId'] ?? null);
        $operations = DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $lost->public_id)->where('action', 'updated')->pluck('operation_id')->all();
        $this->assertSame(['assignAccessCard'], $operations);
    }

    public function test_a_replacement_whose_card_is_the_persons_already_still_unassigns_the_card_it_names(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $lost = $this->cardOf($person);
        $number = $this->newNumber();
        $new = $this->cardOf($person, $number);

        $response = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number, 'replacementFor' => $lost->public_id], $admin['headers']);
        $again = $this->callOperation('POST', $this->cardsOf($person), ['number' => $number, 'replacementFor' => $new->public_id], $admin['headers']);

        $response->assertStatus(201)->assertJsonPath('id', $new->public_id)->assertJsonPath('unassignedAt', null);
        $this->assertNotNull($this->stored(AccessCard::class)->whereKey($lost->id)->value('unassigned_at'), 'The card named is unassigned all the same.');
        $this->assertSame([['personId' => $person->public_id, 'accessCardId' => $lost->public_id]], $this->announced(HookName::AccessCardUnassigned), 'And the person is told, once.');
        $again->assertStatus(201)->assertJsonPath('id', $new->public_id)->assertJsonPath('unassignedAt', null);
        $this->assertNull($this->stored(AccessCard::class)->whereKey($new->id)->value('unassigned_at'), 'A card named as replacing itself is not unassigned.');
        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $person->id)->whereNull('unassigned_at')->count());
    }

    public function test_a_card_to_replace_that_is_not_the_persons_is_an_unknown_reference_and_nothing_is_assigned(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $others = $this->cardOf($this->people->person());

        foreach ([$others->public_id, $this->ids->next()->value, 'not an id'] as $replaced) {
            $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber(), 'replacementFor' => $replaced], $admin['headers'])
                ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['replacementFor']]]);
        }
        $this->assertNull($this->stored(AccessCard::class)->whereKey($others->id)->value('unassigned_at'));
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }

    public function test_a_child_who_has_never_signed_in_is_given_no_card(): void
    {
        $admin = $this->cardAdmin();
        $child = $this->people->person();
        $children = new ScriptedChildrenAwaitingSignIn;
        $children->awaiting = [$child->public_id];
        $this->app->instance(ChildrenAwaitingSignIn::class, $children);

        $this->callOperation('POST', $this->cardsOf($child), ['number' => $this->newNumber()], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'signInNotSetUp');

        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $child->id)->count());
        $this->assertSame([], $this->announced(HookName::AccessCardAssigned));
        $children->awaiting = [];
        $lost = $this->cardOf($child);
        $children->awaiting = [$child->public_id];
        $this->callOperation('POST', $this->cardsOf($child), ['number' => $this->newNumber(), 'replacementFor' => $lost->public_id], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'signInNotSetUp');
        $this->assertNull($this->stored(AccessCard::class)->whereKey($lost->id)->value('unassigned_at'), 'A replacement refused unassigns nothing.');
        $this->assertSame(1, $this->stored(AccessCard::class)->where('person_id', $child->id)->count());
        $children->awaiting = [];
        $this->callOperation('POST', $this->cardsOf($child), ['number' => $this->newNumber()], $admin['headers'])->assertStatus(201);
    }

    public function test_the_people_part_answers_whether_a_child_awaits_a_sign_in_and_a_person_off_any_plan_does_not(): void
    {
        $this->assertSame($this->app->make(PlanChildren::class), $this->app->make(ChildrenAwaitingSignIn::class));
        $this->assertFalse($this->app->make(ChildrenAwaitingSignIn::class)->awaitsSignIn($this->people->person()));
    }

    public function test_assigning_asks_a_recent_reauthentication(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $this->reauthentications(false);

        $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber()], $admin['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }

    public function test_nobody_assigns_without_the_permission_and_no_key_or_personal_token_assigns_at_all(): void
    {
        $member = $this->callers->signedIn();
        $person = $member['person'];
        $viewer = $this->cardAdmin(self::everyPermissionOf([Area::Members, Area::Access], except: [Permission::AccessAccessCardCreate]));
        $key = $this->makeKey($this->admin(self::everyPermissionOf([Area::System, Area::Access, Area::Members]))['headers'], ['access.access.check', 'access.toolSession.end']);
        $body = ['number' => $this->newNumber()];

        $this->callOperation('POST', $this->cardsOf($person), $body, $member['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessCard.create');
        $this->callOperation('POST', $this->cardsOf($person), $body, $viewer['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessCard.create');
        $this->callOperation('POST', $this->cardsOf($person), $body, $key['headers'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'access.accessCard.create');
        $this->callOperation('POST', $this->cardsOf($person), $body)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }

    public function test_the_membership_starting_role_assigns_and_unassigns(): void
    {
        $role = null;
        foreach (StartingRoles::all() as $definition) {
            if ($definition->name === 'Membership') {
                $role = $definition;
            }
        }
        $this->assertNotNull($role);
        $this->assertContains(Permission::AccessAccessCardCreate, $role->permissions);
        $this->assertContains(Permission::AccessAccessCardDelete, $role->permissions);
        $signedIn = $this->callers->admin();
        $made = $this->app->make(RoleService::class)->create(new RoleDefinition('Membership '.$this->ids->next()->value, $role->permissions));
        $this->app->make(RoleGrantService::class)->give($signedIn['person'], $made, null, ActedBy::system());
        $person = $this->people->person();

        $assigned = $this->callOperation('POST', $this->cardsOf($person), ['number' => $this->newNumber()], $signedIn['headers'])->assertStatus(201);
        $this->callOperationFromRead('DELETE', $this->cardsOf($person).'/'.$assigned->json('id'), headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_the_list_holds_every_card_the_newest_first_and_never_a_number(): void
    {
        $member = $this->callers->signedIn();
        $person = $member['person'];
        $olderNumber = $this->newNumber();
        $newerNumber = $this->newNumber();
        $older = $this->cardOf($person, $olderNumber);
        $newer = $this->cardOf($person, $newerNumber);
        $this->cardOf($this->people->person());
        $this->app->make(AccessCards::class)->unassign($older);

        $first = $this->callOperation('GET', $this->cardsOf($person).'?limit=1', headers: $member['headers']);
        $next = $this->callOperation('GET', $this->cardsOf($person).'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $member['headers']);

        $first->assertStatus(200)->assertJsonPath('items.0.id', $newer->public_id)->assertJsonPath('items.0.unassignedAt', null)->assertJsonPath('items.0.personId', $person->public_id);
        $next->assertStatus(200)->assertJsonPath('items.0.id', $older->public_id)->assertJsonPath('nextCursor', null);
        $this->assertNotNull($next->json('items.0.unassignedAt'));
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        foreach ([$first, $next] as $page) {
            $this->assertStringNotContainsString($olderNumber, (string) $page->getContent());
            $this->assertStringNotContainsString($newerNumber, (string) $page->getContent());
        }
    }

    public function test_an_admin_lists_anyones_cards_and_a_member_another_persons_is_answered_as_nobodys(): void
    {
        $person = $this->people->person(name: 'Sample Hidden Person');
        $card = $this->cardOf($person);
        $admin = $this->cardAdmin([Permission::MembersPersonView, Permission::AccessAccessCardView]);
        $member = $this->callers->signedIn();

        $this->callOperation('GET', $this->cardsOf($person), headers: $admin['headers'])->assertStatus(200)->assertJsonPath('items.0.id', $card->public_id);
        $toHidden = $this->callOperation('GET', $this->cardsOf($person), headers: $member['headers']);
        $toNobody = $this->callOperation('GET', $this->cardsOf($this->ids->next()->value), headers: $member['headers']);

        $toNobody->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame([$toNobody->getStatusCode(), $toNobody->getContent()], [$toHidden->getStatusCode(), $toHidden->getContent()]);
        $this->assertStringNotContainsString('Sample Hidden Person', (string) $toHidden->getContent());
    }

    public function test_a_member_unassigns_their_own_card_with_no_reauthentication_and_a_second_unassign_answers_as_the_first(): void
    {
        $member = $this->callers->signedIn();
        $card = $this->cardOf($member['person']);
        $this->reauthentications(false);
        $path = $this->cardsOf($member['person']).'/'.$card->public_id;

        $first = $this->callOperationFromRead('DELETE', $path, headers: $member['headers']);
        $second = $this->callOperationFromRead('DELETE', $path, headers: $member['headers']);

        $first->assertStatus(200)->assertJsonPath('id', $card->public_id)->assertJsonPath('name', 'Sample card');
        $this->assertNotNull($first->json('unassignedAt'));
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame([['personId' => $member['person']->public_id, 'accessCardId' => $card->public_id]], $this->announced(HookName::AccessCardUnassigned), 'Told once.');
        $this->assertSame(['created', 'updated'], DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $card->public_id)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_an_admin_unassigns_another_persons_card_only_behind_a_recent_reauthentication(): void
    {
        $person = $this->people->person();
        $card = $this->cardOf($person);
        $admin = $this->cardAdmin();
        $viewer = $this->cardAdmin([Permission::MembersPersonView, Permission::AccessAccessCardView]);
        $path = $this->cardsOf($person).'/'.$card->public_id;

        // Unassigning is also a person's own, so a caller without it is answered as for a card not theirs.
        $this->callOperationFromRead('DELETE', $path, headers: $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications(false);
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertNull($this->stored(AccessCard::class)->whereKey($card->id)->value('unassigned_at'));
        $this->reauthentications(true);
        $this->callOperationFromRead('DELETE', $path, headers: $admin['headers'])->assertStatus(200);

        $entry = DB::table('audit_entries')->where('record_type', 'accessCard')->where('record_public_id', $card->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$admin['person']->public_id, 'unassignAccessCard'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_card_under_another_persons_path_is_not_found_and_one_at_another_persons_path_refused_and_both_left_as_they_are(): void
    {
        $member = $this->callers->signedIn();
        $card = $this->cardOf($member['person']);
        $other = $this->callers->signedIn();

        $this->callOperationFromRead('DELETE', $this->cardsOf($other['person']).'/'.$card->public_id, headers: $other['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', $this->cardsOf($member['person']).'/'.$this->ids->next()->value, headers: $member['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', $this->cardsOf($member['person']).'/'.$card->public_id, headers: $other['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->stored(AccessCard::class)->whereKey($card->id)->value('unassigned_at'));
    }

    public function test_an_undeclared_field_and_a_number_that_is_not_1_to_64_letters_and_digits_are_refused(): void
    {
        $admin = $this->cardAdmin();
        $person = $this->people->person();
        $path = $this->cardsOf($person);
        $card = $this->cardOf($person);

        $this->callOperation('POST', $path, ['number' => $this->newNumber(), 'personId' => 'x'], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('GET', $path.'?name=Sample', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperationFromRead('DELETE', $path.'/'.$card->public_id.'?reason=lost', headers: $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        foreach ([[], ['number' => ''], ['number' => str_repeat('7', 65)], ['number' => '0004 2133'], ['number' => '00042133-7'], ['number' => "00042133\n"], ['number' => 42133], ['number' => 'ÄB12']] as $body) {
            $refused = $this->callOperation('POST', $path, $body, $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['number']]]);
            if (is_string($body['number'] ?? null) && $body['number'] !== '') {
                $this->assertStringNotContainsString(trim($body['number']), (string) $refused->getContent(), 'A refused number is not drawn back.');
            }
        }
        foreach (['', str_repeat('a', 101)] as $name) {
            $this->callOperation('POST', $path, ['number' => $this->newNumber(), 'name' => $name], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        }
        $this->callOperation('POST', $path, ['number' => str_repeat('7', 64)], $admin['headers'])->assertStatus(201);
        $this->assertSame(2, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }
}
