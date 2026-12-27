<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Catalogue\Permission;

/** A person's cards as the include `accessCards` of their read (API-25, ACC-6). */
final class AccessCardsIncludeTest extends AccessCardsTestCase
{
    public function test_the_include_is_the_lists_first_page_and_the_person_reads_their_own(): void
    {
        $member = $this->callers->signedIn();
        $person = $member['person'];
        $number = $this->newNumber();
        $this->cardOf($person, $number);
        $this->cardOf($person);
        $admin = $this->cardAdmin([Permission::MembersPersonView, Permission::AccessAccessCardView]);

        foreach ([$member, $admin] as $caller) {
            $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=accessCards', headers: $caller['headers'])->assertStatus(200);
            $list = $this->callOperation('GET', $this->cardsOf($person), headers: $caller['headers'])->assertStatus(200);
            $this->assertCount(2, (array) $read->json('included.accessCards.items'));
            $this->assertSame($list->json('items'), $read->json('included.accessCards.items'));
            $this->assertStringNotContainsString($number, (string) $read->getContent());
        }
    }

    public function test_a_caller_without_the_lists_permission_is_not_given_it_or_offered_it(): void
    {
        $person = $this->people->person();
        $this->cardOf($person);
        $members = $this->cardAdmin([Permission::MembersPersonView]);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=accessCards', headers: $members['headers'])->assertStatus(200);

        $this->assertNull($read->json('included.accessCards'));
        $this->assertNotContains('accessCards', (array) $read->json('includable'));
    }
}
