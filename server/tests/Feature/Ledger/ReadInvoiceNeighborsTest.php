<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\Permissions\PermissionFunction;
use App\Support\Ledger\LedgerReferences;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\HidingPermissionAnswer;

/**
 * readInvoiceNeighbors (docs/design.md ADM-1, R526, PAY-5, SEC-10, R129): an invoice's place in a list of
 * invoices under the list's own filters, the newest first. The invoices on either side are those beside
 * it on the list's own pages; an invoice the filter no longer keeps keeps its place; a payer not on file
 * keeps nothing; an invoice whose payer the caller may not name is answered not found; and the call is
 * refused as the list is.
 */
final class ReadInvoiceNeighborsTest extends LedgerTestCase
{
    /** What the list's callers hold. */
    private const array LISTS = [Permission::MoneyInvoiceList, Permission::MembersPersonView];

    public function test_the_invoices_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        [, $as] = $this->signedIn(self::LISTS);
        $payer = $this->people->person();
        foreach ([500, 700, 900] as $amount) {
            $this->ledgerRows->invoice($payer, [$amount]);
        }
        $query = 'personId='.$payer->public_id;
        $listed = array_map(static fn (array $item): string => (string) $item['id'], (array) $this->callOperation('GET', '/api/v1/invoices?'.$query, headers: $as)->assertStatus(200)->json('items'));
        $this->assertCount(3, $listed);

        foreach ($listed as $place => $id) {
            $placed = $this->callOperation('GET', "/api/v1/invoices/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

            $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the invoice at {$place}.");
            $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the invoice at {$place}.");
            $this->assertSame([$place + 1, 3, true], [$placed->json('place'), $placed->json('total'), $placed->json('inList')]);
        }
        $named = $this->callOperation('GET', "/api/v1/invoices/{$listed[1]}/neighbors?{$query}", headers: $as);
        $this->assertSame(LedgerReferences::of($listed[0]), $named->json('previous.name'), 'A neighbor is named by its short reference, cut from its id.');
    }

    public function test_an_invoice_the_filter_no_longer_keeps_keeps_its_place_and_a_payer_not_on_file_keeps_nothing(): void
    {
        [, $as] = $this->signedIn(self::LISTS);
        $payer = $this->people->person();
        $first = $this->ledgerRows->invoice($payer, [500]);
        $paid = $this->ledgerRows->invoice($payer, [700]);
        $last = $this->ledgerRows->invoice($payer, [900]);
        $this->ledgerRows->pay($paid);

        $left = $this->callOperation('GET', "/api/v1/invoices/{$paid->public_id}/neighbors?personId={$payer->public_id}&state=open", headers: $as)->assertStatus(200);
        $nobody = $this->callOperation('GET', "/api/v1/invoices/{$first->public_id}/neighbors?personId=".$this->unknownId()->value, headers: $as)->assertStatus(200);

        $this->assertSame([$last->public_id, $first->public_id, false, null, 2], [$left->json('previous.id'), $left->json('next.id'), $left->json('inList'), $left->json('place'), $left->json('total')]);
        $this->assertSame([null, null, false, 0], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('inList'), $nobody->json('total')]);
    }

    public function test_an_invoice_whose_payer_the_caller_may_not_name_is_answered_as_an_id_that_names_nothing(): void
    {
        [, $as] = $this->signedIn(self::LISTS);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [500]);
        $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
        $this->app->instance(PermissionAnswer::class, $hiding);
        $hiding->hide($payer->publicId(), VisibilityClass::Name);

        $badInput = $this->callOperation('GET', "/api/v1/invoices/{$invoice->public_id}/neighbors?undeclared=1", headers: $as);
        $read = $this->callOperation('GET', "/api/v1/invoices/{$invoice->public_id}/neighbors", headers: $as);
        $unknown = $this->callOperation('GET', '/api/v1/invoices/'.$this->unknownId()->value.'/neighbors?undeclared=1', headers: $as);

        $this->assertSame($unknown->assertStatus(404)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $read->getContent());
    }

    public function test_the_call_refuses_what_the_list_refuses(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [500]);
        [, $own] = $this->signedIn(person: $this->payerOf($invoice));
        [, $personal] = $this->signedIn(self::LISTS, TokenScope::PersonalToken);
        [, $moneyOnly] = $this->signedIn([Permission::MoneyInvoiceList]);
        [, $as] = $this->signedIn(self::LISTS);
        $path = "/api/v1/invoices/{$invoice->public_id}/neighbors";
        $countedBefore = (int) DB::table('security_events')->where('kind', 'permissionRefused')->sum('count');

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $path, headers: $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', $path, headers: $moneyOnly)->assertStatus(404);
        $this->assertGreaterThan($countedBefore, (int) DB::table('security_events')->where('kind', 'permissionRefused')->sum('count'), 'A refusal is counted as a security event.');
        $this->callOperation('GET', $path.'?state=owing', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperation('GET', $path.'?limit=2', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit']]]);
    }
}
