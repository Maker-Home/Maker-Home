<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\RecurringItem;

/**
 * What a recurring item is to its caller (docs/design.md SVC-8, SEC-10): its read says whether ending it
 * would take them, and ending it takes exactly those it says so of. The holder, signed in or by a personal
 * token, and the person who pays for it may; an admin who reads it and is neither may not; a key that reads it may not. A row of a list
 * carries none of it.
 */
final class RecurringItemYoursTest extends RecurringItemsTestCase
{
    public function test_the_read_says_who_may_end_it_and_ending_takes_exactly_those(): void
    {
        $family = $this->fixture->family();
        $payer = $family['payer'];
        $adult = $family['adult'];
        $this->savedFake($payer, $this->plugin);
        $holding = $this->holdings->taken($adult, $this->items->term($this->items->item(monthly: 3000, numbered: false), ItemPriceTerm::Monthly), $payer)->holding;
        $this->assertInstanceOf(RecurringItem::class, $holding);
        $this->work();
        $path = '/api/v1/recurringItems/'.$holding->public_id;

        [, $admin] = $this->signedIn([Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [, $personal] = $this->signedInWithPersonalToken(person: $adult);
        [, $keys] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'), 'permissions' => [Permission::MembersRecurringItemView->value, Permission::MembersPersonView->value, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView->value]], $keys);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());
        $key = ['MH-Integration-Key' => (string) $made->json('key')];
        foreach (['an admin who is neither' => $admin, 'a key' => $key] as $who => $headers) {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonPath('yours.mayEnd', false);
            $this->assertContains($this->callOperationFromRead('POST', $path.'/end', null, $headers)->getStatusCode(), [403, 404], "Ending does not take {$who}.");
            $this->assertNull($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->ending_asked_at, "{$who} does not end it.");
        }

        [, $asHolder] = $this->signedIn(person: $adult);
        [, $asPayer] = $this->signedIn(person: $payer);
        foreach (['the holder\'s personal token' => $personal, 'the holder' => $asHolder, 'the payer' => $asPayer] as $who => $headers) {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('yours.mayEnd', true);
            $this->callOperationFromRead('POST', $path.'/end', null, $headers)->assertStatus(200)->assertJsonPath('yours.mayEnd', true);
            $this->assertNotNull($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->ending_asked_at, "{$who} ends it.");
        }

        $rows = (array) $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/recurringItems', headers: $asHolder)->assertStatus(200)->json('items');
        $this->assertContains($holding->public_id, array_column($rows, 'id'));
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('yours', (array) $row, 'A row of a list carries no yours.');
        }
    }
}
