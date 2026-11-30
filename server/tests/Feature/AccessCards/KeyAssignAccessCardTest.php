<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Catalogue\Permission;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key assigns an access card (docs/design.md ACC-6, API-22, AUD-1): a key given the
 * permission assigns a card, and the card names the key as who assigned it and no person, with the key as
 * its audit entry's actor; a repeat for the same person answers the card as it stands. The key is given
 * only to a reader who may see integration keys. A key without the permission is refused. A person's card
 * names the person, and so does one assigned by a personal token and one by the frontend's key beside a
 * person's token. Until the migration that keeps the key has run, a key is refused and a person's card is
 * taken.
 */
final class KeyAssignAccessCardTest extends KeyActsTestCase
{
    public function test_a_key_assigns_a_card_once_and_it_names_the_key_and_no_person(): void
    {
        $made = $this->cardKey();
        $person = $this->people->person();
        $number = $this->newNumber();

        $first = $this->assign($person, $number, KeysAlone::headers($made))->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('assignedBy', null);
        $second = $this->assign($person, $number, KeysAlone::headers($made))->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'), 'A repeat answers the card as it stands.');
        $card = $this->stored(AccessCard::class)->where('public_id', $first->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$card->assigned_by_person_id, $card->assigned_by_integration_key_id]);
        $this->assertActorIsTheKey($card->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'access_cards', $card->id, 'assigned', $person->id);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->cardKey();
        $person = $this->people->person();
        $this->assign($person, $this->newNumber(), KeysAlone::headers($made))->assertStatus(201);
        [, $seeing] = $this->signedIn([Permission::AccessAccessCardView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::AccessAccessCardView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', $this->cardsOf($person), headers: $seeing)->assertStatus(200)->assertJsonPath('items.0.assignedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', $this->cardsOf($person), headers: $unseeing)->assertStatus(200)->assertJsonPath('items.0.assignedBy', null)->assertJsonPath('items.0.assignedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_assigned(): void
    {
        $made = $this->key([Permission::AccessAccessCardView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();

        $this->assign($person, $this->newNumber(), KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $permissions = [Permission::AccessAccessCardCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner, $token] = $this->withPersonalToken($permissions);
        [$beside, $besideHeaders] = $this->besideFrontendKey($permissions);

        $byPerson = (string) $this->assign($this->people->person(), $this->newNumber(), $as)->assertStatus(201)->assertJsonPath('assignedBy.id', $admin->public_id)->json('id');
        $byToken = (string) $this->assign($this->people->person(), $this->newNumber(), $token)->assertStatus(201)->json('id');
        $byFrontend = (string) $this->assign($this->people->person(), $this->newNumber(), $besideHeaders)->assertStatus(201)->json('id');

        $this->assertSame([$admin->id, null], $this->assignersOf($byPerson));
        $this->assertSame([$owner->id, null], $this->assignersOf($byToken));
        $this->assertSame([$beside->id, null], $this->assignersOf($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_card_is_taken(): void
    {
        $made = $this->cardKey();
        [$admin, $as] = $this->signedIn([Permission::AccessAccessCardCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();
        $other = $this->people->person();

        $this->whileColumnIsPending('access_cards', 'assigned_by_integration_key_id', [], function () use ($made, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->assign($person, $this->newNumber(), KeysAlone::headers($made)));
            $this->assign($other, $this->newNumber(), $as)->assertStatus(201);

            $this->assertSame(0, $this->stored(AccessCard::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(AccessCard::class)->where('person_id', $other->id)->sole()->assigned_by_person_id);
        });
    }

    /**
     * A key given the permission to assign cards.
     */
    private function cardKey(): MadeKey
    {
        return $this->key([Permission::AccessAccessCardCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * A card's number no other card has.
     */
    private function newNumber(): string
    {
        return substr(bin2hex(random_bytes(12)), 0, 24);
    }

    /**
     * The path of a person's cards.
     *
     * @param  Person  $person  The person.
     */
    private function cardsOf(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/accessCards';
    }

    /**
     * Assign a card to a person through the API.
     *
     * @param  Person  $person  The person.
     * @param  string  $number  The card's number.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function assign(Person $person, string $number, array $headers): TestResponse
    {
        return $this->callOperation('POST', $this->cardsOf($person), ['number' => $number], $headers);
    }

    /**
     * Who a card records as having assigned it: the person and the key.
     *
     * @param  string  $cardId  The card's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function assignersOf(string $cardId): array
    {
        $card = $this->stored(AccessCard::class)->where('public_id', $cardId)->sole();

        return [$card->assigned_by_person_id, $card->assigned_by_integration_key_id];
    }
}
