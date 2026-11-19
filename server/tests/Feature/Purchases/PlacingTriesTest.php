<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Purchases\PurchaseState;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Payment;
use App\Models\People\ContactPoint;
use App\Models\Purchases\PurchaseMade;
use App\Services\Agreements\AgreementBook;
use App\Services\Ledger\LedgerNotices;
use App\Services\Purchases\Purchases;
use App\Support\Agreements\NewAgreement;
use App\Support\Purchases\PurchaseView;
use App\Support\Purchases\StartedPurchase;
use App\Support\Refusal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TableText;

/**
 * Placing a purchase is tried again (docs/design.md PAY-2, AGR-2; decision 11 of the plan): a fault that
 * passes is not final, so a paid purchase whose type throws once is placed on its next try, and one that
 * always throws is unfulfilled after the third, each failure logged with where it was thrown and never with
 * a database's words; a signature the purchase requires that is not recorded fails placing; a purchase with
 * nothing to pay that cannot be placed keeps nothing; and a payment that a paid line's handler could not
 * apply sends no welcome and tells the buyer.
 */
final class PlacingTriesTest extends PurchasesTestCase
{
    /** What the log says of each failed try. */
    private const string FAILED_TRY = 'A purchase\'s type failed while placing it';

    public function test_a_type_that_throws_once_is_placed_on_its_second_try_with_one_person_one_invoice_and_one_payment(): void
    {
        $email = 'again-'.bin2hex(random_bytes(5)).'@example.org';
        $started = $this->purchases->made([1800], email: $email);
        $this->type->throwsTimes = 1;

        [$id] = $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame([2, 1, 1], [$this->type->tries, $this->type->places, $this->type->placedTold]);
        $this->assertSame(1, $this->stored(ContactPoint::class)->whereRaw('lower(value) = lower(?)', [$email])->count(), 'One person is made.');
        $this->assertNotNull($purchase->invoice_id);
        $payment = $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->sole();
        $this->assertSame(0, (int) $this->stored(Credit::class)->where('from_payment_id', $payment->id)->sum('amount'), 'The payment paid the invoice.');
    }

    public function test_a_type_that_always_throws_is_unfulfilled_after_three_tries_each_logged_with_where_it_was_thrown(): void
    {
        $log = $this->recordedLog();
        $started = $this->purchases->made([1800]);
        $this->type->throws = true;

        $this->pay($started);

        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame(3, $this->type->tries);
        $failed = $this->failedTries($log->entries(), $started);
        $this->assertSame([1, 2, 3], array_map(static fn (array $entry): mixed => $entry['context']['try'] ?? null, $failed));
        foreach ($failed as $entry) {
            $this->assertSame([\RuntimeException::class, 'The test type fails while placing.', null], [$entry['context']['thrown'], $entry['context']['message'] ?? null, $entry['context']['sqlState'] ?? null]);
            $this->assertStringEndsWith('TestPurchaseType.php', (string) $entry['context']['file']);
            $this->assertIsInt($entry['context']['line']);
        }
    }

    public function test_a_database_failure_while_placing_is_logged_with_its_state_and_never_its_words(): void
    {
        $log = $this->recordedLog();
        $started = $this->purchases->made([1800]);
        $typed = 'typed-'.bin2hex(random_bytes(5));
        $driver = new \PDOException('SQLSTATE[40001]: serialization failure near '.$typed);
        $driver->errorInfo = ['40001', 7, 'serialization failure near '.$typed];
        $this->type->failure = new QueryException('pgsql', 'insert into people (name) values (?)', [$typed], $driver);
        $this->type->throwsTimes = 1;

        $this->pay($started);

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $failed = $this->failedTries($log->entries(), $started);
        $this->assertCount(1, $failed);
        $this->assertSame([QueryException::class, '40001'], [$failed[0]['context']['thrown'], $failed[0]['context']['sqlState']]);
        $this->assertArrayNotHasKey('message', $failed[0]['context']);
        $this->assertFalse(str_contains(json_encode($log->entries(), JSON_THROW_ON_ERROR), $typed), 'No log line holds what was typed.');
    }

    public function test_a_required_signature_that_is_refused_leaves_nothing_placed(): void
    {
        [$agreement, $version] = $this->agreement();
        $this->type->agreements = [[$version, 1, true]];
        $this->type->withSecondPerson = true;
        $started = $this->purchases->made([1800]);
        $this->signFor($started, $agreement, $version, 1);

        $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(PurchaseState::Unfulfilled, $this->app->make(Purchases::class)->stateOf($purchase), 'An adult signed for by the buyer is refused, and the signature is required.');
        $this->assertNull($purchase->invoice_id);
        $this->assertSame(0, $this->stored(PurchaseMade::class)->where('purchase_id', $purchase->id)->count());
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('agreement_version_id', $version->id)->count());
    }

    public function test_a_signature_not_required_that_is_refused_is_logged_at_error_and_the_rest_is_placed(): void
    {
        $log = $this->recordedLog();
        [$agreement, $version] = $this->agreement();
        $this->type->agreements = [[$version, 1, false]];
        $this->type->withSecondPerson = true;
        $started = $this->purchases->made([1800]);
        $this->signFor($started, $agreement, $version, 1);

        $this->pay($started);

        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertTrue($log->has('error', 'A signature kept with a purchase was not recorded'));
    }

    public function test_a_free_purchase_that_cannot_be_given_makes_nothing_and_stays_open(): void
    {
        $email = 'free-'.bin2hex(random_bytes(5)).'@example.org';
        $started = $this->purchases->made([0], email: $email);
        $this->type->notGiven = 'The class was removed.';

        $this->callOperation('POST', '/api/v1/purchases/'.$started->view->purchase->public_id.'/completion', ['secret' => $started->secret])
            ->assertStatus(503)->assertJsonPath('error.code', RefusalCode::Unavailable->value)->assertJsonPath('error.message', 'This could not be completed. Nothing was charged.');

        $this->assertSame(PurchaseState::Open, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertNull($this->stand($started)->buyer_person_id);
        $this->assertSame(0, $this->stored(ContactPoint::class)->whereRaw('lower(value) = lower(?)', [$email])->count(), 'No person is made.');
    }

    public function test_a_payment_that_a_handler_of_its_line_could_not_apply_sends_no_welcome_and_tells_the_buyer(): void
    {
        $handler = $this->handlerOf(InvoiceLineType::Fee);
        $handler->throws = true;
        $started = $this->purchases->made([1800]);

        $this->pay($started);

        $purchase = $this->stand($started);
        $this->assertSame(0, $this->type->placedTold, 'The type is not told, so no welcome is sent.');
        $payment = $this->stored(Payment::class)->where('payer_person_id', $purchase->buyer_person_id)->sole();
        $this->assertSame([LedgerNotices::PAYMENT_UNAPPLIED], $this->noticesQueued($payment->public_id), 'The buyer is told by the one message, and sent no receipt.');
        $this->assertFalse(TableText::anyHolds(['jobs'], $purchase->public_id), 'No notice of the purchase\'s own is pushed.');
        $credit = $this->stored(Credit::class)->where('from_payment_id', $payment->id)->where('awaiting_decision', true)->sole();
        $this->assertSame(1800, $credit->amount, 'The payment waits for a decision.');
        $this->assertStringEndsWith(' could not be completed.', $credit->reason);
    }

    /**
     * The lines that say a try of placing a purchase failed.
     *
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries  The log.
     * @param  StartedPurchase  $started  The purchase.
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function failedTries(array $entries, StartedPurchase $started): array
    {
        return array_values(array_filter($entries, static fn (array $entry): bool => $entry['level'] === 'error' && $entry['message'] === self::FAILED_TRY && ($entry['context']['purchaseId'] ?? null) === $started->view->purchase->public_id));
    }

    /**
     * A new agreement of the test's own, with its first version.
     *
     * @return array{0: Agreement, 1: AgreementVersion}
     */
    private function agreement(): array
    {
        $book = $this->app->make(AgreementBook::class);
        $made = DB::transaction(fn (): Agreement|Refusal => $book->create(new NewAgreement('waiver'.bin2hex(random_bytes(5)), 'Liability waiver', 'The first text.', false, null)));
        $this->assertInstanceOf(Agreement::class, $made);

        return [$made, $book->currentVersions([$made])[$made->id]];
    }

    /**
     * Keep a signature with a purchase, as its buyer gives one for an attendee.
     *
     * @param  StartedPurchase  $started  The purchase.
     * @param  Agreement  $agreement  The agreement.
     * @param  AgreementVersion  $version  The version signed.
     * @param  int  $attendee  For whom.
     */
    private function signFor(StartedPurchase $started, Agreement $agreement, AgreementVersion $version, int $attendee): void
    {
        $signed = DB::transaction(fn (): PurchaseView|Refusal => $this->app->make(Purchases::class)->sign($this->stand($started), $agreement->key, $version->number, 'Sample Buyer', $attendee));
        $this->assertInstanceOf(PurchaseView::class, $signed);
    }
}
