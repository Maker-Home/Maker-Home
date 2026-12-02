<?php

declare(strict_types=1);

namespace Tests\Feature\AccessCards;

use App\Enums\Catalogue\Permission;
use App\Services\AccessCards\AccessCardsInclude;
use App\Support\Api\PageRequest;
use Illuminate\Support\Facades\DB;

/**
 * A person's cards as the include `accessCards` of their read (docs/design.md API-25, R577, ACC-6): the
 * first page of listAccessCards, given to a caller who holds the list's permission for the person, the
 * person themselves included, and left out and not offered to one who does not; read in four statements,
 * the cards and who assigned them and two that count its total, whatever the number of cards; never a number.
 */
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

    public function test_it_runs_four_statements_with_its_total_whatever_the_number_of_cards(): void
    {
        $person = $this->people->person();
        $assigner = $this->people->person();
        $include = $this->app->make(AccessCardsInclude::class);
        $count = function () use ($include, $person): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $include->page($person, new PageRequest(null, PageRequest::DEFAULT_LIMIT, returnTotalSize: true));
            $statements = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $statements;
        };
        $this->cardOf($person, assignedBy: $assigner);
        $few = $count();
        for ($made = 0; $made < 60; $made++) {
            $this->cardOf($person, assignedBy: $made % 2 === 0 ? $assigner : $this->people->person());
        }
        $many = $count();

        $this->assertSame([$few, $many], [$include->statements(), $include->statements()]);
        $this->assertSame('readPerson', $include->name()::read());
    }
}
