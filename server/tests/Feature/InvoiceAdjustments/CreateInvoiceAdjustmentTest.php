<?php

declare(strict_types=1);

namespace Tests\Feature\InvoiceAdjustments;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\InvoiceAdjustments\CreateInvoiceAdjustmentRequest;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Ledger\LedgerTestCase;
use Tests\Support\Roles\GivesPermissions;

/**
 * createInvoiceAdjustment (docs/design.md PAY-5, PAY-16, PRM-1, SEC-28): a void or an amount waived of a line, made
 * as a record of its own at the invoice's adjustments and answered as that record. It names the payer of the
 * invoice, so a caller who may make adjustments but may not see the payer's money or name is answered as for an
 * invoice that does not exist, and nothing is written.
 */
final class CreateInvoiceAdjustmentTest extends LedgerTestCase
{
    use GivesPermissions;

    /** The keys of a caller who may adjust and see the invoice, but not the payer's money. */
    private const array WITHOUT_MONEY = [Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_an_admin_waives_part_of_a_line_and_is_answered_the_adjustment_once_for_one_key(): void
    {
        [$admin, $as] = $this->holding([...self::WITHOUT_MONEY, Permission::MoneyAccountView]);
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $body = ['type' => 'waive', 'lineId' => $line->public_id, 'amount' => ['amount' => 250, 'currency' => self::CURRENCY], 'reason' => 'Goodwill.'];
        $headers = [...$as, 'Idempotency-Key' => 'adjustment-'.$this->unknownId()->value];

        $first = $this->adjust($invoice->public_id, $body, $headers)->assertStatus(201)
            ->assertJsonPath('invoiceId', $invoice->public_id)->assertJsonPath('lineId', $line->public_id)
            ->assertJsonPath('type', 'waive')->assertJsonPath('amount', ['amount' => 250, 'currency' => self::CURRENCY])->assertJsonPath('reason', 'Goodwill.');
        $this->adjust($invoice->public_id, $body, $headers)->assertStatus(201)->assertJsonPath('id', $first->json('id'));

        $adjustment = $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->sole();
        $this->assertSame([(string) $first->json('id'), $admin->id], [$adjustment->public_id, $adjustment->made_by_person_id]);
        $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as)->assertOk()
            ->assertJsonPath('owed.amount', 750)->assertJsonPath('lines.0.adjustments.0.id', $first->json('id'));
    }

    public function test_a_caller_who_may_adjust_but_not_see_the_payer_is_answered_not_found_and_nothing_is_written(): void
    {
        $invoice = $this->ledgerRows->invoice(amounts: [1000]);
        $line = $this->app->make(LedgerReader::class)->linesOf($invoice)[0];
        $body = ['type' => 'void', 'lineId' => $line->public_id, 'amount' => ['amount' => 1000, 'currency' => self::CURRENCY], 'reason' => 'Raised in error.'];
        [, $withoutMoney] = $this->holding(self::WITHOUT_MONEY);
        [, $withoutName] = $this->holding([Permission::MoneyInvoiceAdjustmentCreate, Permission::MoneyInvoiceView, Permission::MoneyAccountView]);

        foreach ([$withoutMoney, $withoutName] as $as) {
            $this->adjust($invoice->public_id, $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }

        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->count());
    }

    /**
     * A person signed in with a second factor proved, holding the permissions given.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @return array{0: Person, 1: array<string, string>} The person and the headers that call as them.
     */
    private function holding(array $permissions): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $this->givePermissions($made['person'], $permissions);

        return [$made['person'], $made['headers']];
    }

    /**
     * Post an adjustment to an invoice, forgetting the form request the call bound.
     *
     * @param  string  $invoiceId  The invoice's id.
     * @param  array<string, mixed>  $body  The adjustment.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function adjust(string $invoiceId, array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/invoices/'.$invoiceId.'/adjustments', $body, $headers);
        $this->app->forgetInstance(CreateInvoiceAdjustmentRequest::class);

        return $response;
    }
}
