<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\HookAnnouncer;
use App\Contracts\Notifications\Notifier;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\CreditPayouts\OrderCreditPayoutRequest;
use App\Http\Requests\InvoiceAdjustments\CreateInvoiceAdjustmentRequest;
use App\Http\Requests\Invoices\ListInvoicesRequest;
use App\Http\Requests\Invoices\RaiseInvoiceRequest;
use App\Http\Requests\Invoices\ReadInvoiceNeighborsRequest;
use App\Http\Requests\Payments\ListPaymentsRequest;
use App\Http\Requests\Payments\RecordExternalPaymentRequest;
use App\Jobs\Ledger\SendLedgerNotice;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipAnnouncements;
use App\Services\Memberships\MembershipService;
use App\Support\System\SystemSettings;
use Database\Fixtures\LedgerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Ledger\RecordingPaidLineHandler;
use Tests\Support\SignInPages\RecordingNotifier;
use Tests\Support\Stubs\FakePriceQuotes;

/**
 * The base of the ledger part's integration and operation tests, on the memberships part's base: a person
 * acting, every setting at its default but the organization's currency, reauthentications the test gives, real
 * callers and the real permission function. Hooks go through the real outbox, so a test reads what was
 * announced from the rows a commit kept and a rollback took away; the price quote is the fake that prices
 * at face value; notices are kept by a notifier that sends nothing. A POST a test sends with no
 * `Idempotency-Key` is sent with a fresh one, as a client does, since the operations that move money by
 * hand are refused without one; a test of that refusal sends none ({@see self::$freshKeyForEachWrite}).
 */
abstract class LedgerTestCase extends MembershipsTestCase
{
    /** The currency the tests charge in. */
    protected const string CURRENCY = 'USD';

    /** The form requests an operation of the tag binds, forgotten after each call. */
    private const array FORM_REQUESTS = [RaiseInvoiceRequest::class, CreateInvoiceAdjustmentRequest::class, RecordExternalPaymentRequest::class, OrderCreditPayoutRequest::class, ListInvoicesRequest::class, ListPaymentsRequest::class, ReadInvoiceNeighborsRequest::class];

    protected LedgerFixture $ledgerRows;

    protected FakePriceQuotes $quotes;

    protected RecordingNotifier $notifier;

    /** Whether a POST sent with no `Idempotency-Key` is given a fresh one. */
    protected bool $freshKeyForEachWrite = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The ledger is tested by itself: a part's own handler of a type of line, such as the membership's
        // term, is set aside, and a test registers its recording one with handlerOf().
        $this->swap(PaidLineHandlers::class, new PaidLineHandlers);
        $this->app->forgetInstance(Ledger::class);
        $this->app->forgetInstance(HookAnnouncer::class);
        // The memberships' own announcements stay with the memberships' base's recorder, which its tests read.
        $this->app->when([MembershipAnnouncements::class, MembershipService::class])->needs(HookAnnouncer::class)->give(fn (): HookAnnouncer => $this->hooks);
        // The agreements' signatures are one instance, made while the memberships' base had its own announcer
        // bound, since a grant judges agreements (CERT-15); it is made again with the announcer of the run.
        $this->app->forgetInstance(AgreementRepository::class);
        $this->app->forgetInstance(AgreementSignatures::class);
        $this->settings->set(SystemSettings::ORGANIZATION_CURRENCY, self::CURRENCY);
        $this->quotes = new FakePriceQuotes;
        $this->swap(PriceQuotes::class, $this->quotes);
        $this->notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $this->notifier);
        $this->ledgerRows = $this->app->make(LedgerFixture::class);
    }

    /**
     * Call an operation, as the base class does, with a fresh idempotency key on a POST that names none,
     * forgetting the ledger's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        if ($this->freshKeyForEachWrite && $method === 'POST' && ! array_key_exists('Idempotency-Key', $headers)) {
            $headers['Idempotency-Key'] = 'fresh-'.$this->unknownId()->value;
        }
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * The ledger's writer.
     */
    protected function ledger(): Ledger
    {
        return $this->app->make(Ledger::class);
    }

    /**
     * How many hooks of one name the outbox holds about one record.
     *
     * @param  string  $hook  The hook's name.
     * @param  string  $idName  The name of the id the hook carries.
     * @param  string  $id  The record's public id.
     */
    protected function hooksAbout(string $hook, string $idName, string $id): int
    {
        return DB::table('hook_outbox')->where('name', $hook)->whereRaw('ids->>? = ?', [$idName, $id])->count();
    }

    /**
     * The ledger's notices on the job queue about one record, by key.
     *
     * @param  string  $recordId  The record's public id.
     * @return list<string> The keys, in the order they were pushed.
     */
    protected function noticesQueued(string $recordId): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendLedgerNotice::class]]) : null;
            if ($sent instanceof SendLedgerNotice && $sent->recordId === $recordId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * Run the job that sends one of the ledger's notices, as the worker would.
     *
     * @param  string  $key  The notice's key.
     * @param  string  $recordId  The record's public id.
     */
    protected function runNotice(string $key, string $recordId): void
    {
        (new SendLedgerNotice($key, $recordId))->handle($this->app->make(LedgerNotices::class));
    }

    /**
     * A handler that keeps what it is handed, registered for a type of line.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    protected function handlerOf(InvoiceLineType $type): RecordingPaidLineHandler
    {
        $handler = new RecordingPaidLineHandler;
        $this->app->make(PaidLineHandlers::class)->register($type, static fn (): RecordingPaidLineHandler => $handler);

        return $handler;
    }

    /**
     * An invoice's lines, in their order.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return list<InvoiceLine>
     */
    protected function linesOf(Invoice $invoice): array
    {
        return $this->app->make(LedgerReader::class)->linesOf($invoice);
    }

    /**
     * An invoice's payer.
     *
     * @param  Invoice  $invoice  The invoice.
     */
    protected function payerOf(Invoice $invoice): Person
    {
        return $this->app->make(LedgerReader::class)->view($invoice)->payer;
    }
}
