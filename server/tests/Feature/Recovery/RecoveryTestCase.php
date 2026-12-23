<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStatus;
use App\Enums\Recovery\RecoveryCause;
use App\Http\Requests\Recovery\AddRecoveryCaseNoteRequest;
use App\Http\Requests\Recovery\HoldRecoveryCaseRequest;
use App\Http\Requests\Recovery\ListPersonRecoveryCasesRequest;
use App\Http\Requests\Recovery\ListRecoveryCasesRequest;
use App\Http\Requests\Recovery\ReadRecoveryCaseRequest;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Jobs\Recovery\AnnounceRecoveryMoments;
use App\Jobs\Recovery\RetryFailedCharges;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\TextSettings;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Payments\PaymentsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\Notifications\RecordingTransport;

/**
 * The base of the recovery part's integration and operation tests, on the payments part's base.
 *
 * It gives each test real people, ledger rows, charges carried out by the worker against the fake payment company, real
 * cases, sequences and links, a transport that carries email, and a notifier that keeps what it was handed. The clock
 * starts at noon, in the decent hours for a text, and is moved by whole days.
 */
abstract class RecoveryTestCase extends PaymentsTestCase
{
    /** The frontend's address the messages lead to. */
    protected const string FRONTEND = 'https://frontend.example.org';

    protected InstalledPlugin $plugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The payments part's base sets every part's follow-up of a charge aside; this one puts the
        // retry's back, the one under test.
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::RecoveryRetry, function (Charge $charge): void {
            $this->app->make(RecoveryRetries::class)->followUp($charge);
        });
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(12, 0));
        $this->app->make(MarkedFrontends::class)->onFile(self::FRONTEND);
        $this->settings->set(TextSettings::DECENT_FROM, 0);
        $this->settings->set(TextSettings::DECENT_UNTIL, 24);
        $this->plugin = $this->fakePlugin();
        // A transport that carries email is on, as a channel no transport carries is never offered (NTF-6).
        $abilities = ['carriesEmail'];
        $transport = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->readFolders();
        $this->enable($transport);
    }

    /**
     * Call an operation, forgetting the recovery part's form request after it.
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
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([ReadRecoveryCaseRequest::class, ListRecoveryCasesRequest::class, ListPersonRecoveryCasesRequest::class, AddRecoveryCaseNoteRequest::class, HoldRecoveryCaseRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * An invoice of one thing for a payer whose saved method's charges end as a word chooses, charged and
     * carried out, so its charge has its outcome.
     *
     * @param  Person  $payer  The payer, who is given the method.
     * @param  string  $word  How the charge ends: a reason of failure, or `succeeded`.
     * @param  InvoiceLineType  $type  The type of the thing's line.
     * @param  ?string  $forId  The thing; a new id when null.
     * @param  int  $amount  The line's price, in minor units.
     * @return array{invoice: Invoice, charge: Charge, forId: string}
     */
    protected function chargedInvoice(Person $payer, string $word = 'tryAgainLater', InvoiceLineType $type = InvoiceLineType::ItemTerm, ?string $forId = null, int $amount = 2500): array
    {
        $this->savedFake($payer, $this->plugin, $word);
        $forId ??= $this->unknownId()->value;
        $invoice = $this->ledgerRows->invoice($payer, [$amount], $type, forId: $forId);
        $charge = $this->payments->charge($invoice);
        $this->work();

        return ['invoice' => $invoice, 'charge' => $charge->refresh(), 'forId' => $forId];
    }

    /**
     * A case opened, as the follow-up of a failed charge opens one, for every line of an invoice.
     *
     * @param  Invoice  $invoice  The invoice whose lines failed.
     * @param  ?Charge  $charge  The charge that failed; null for a payer with no saved method.
     * @param  ?RecoveryCause  $cause  Why; the charge's reason, or no saved method, when null.
     */
    protected function openCase(Invoice $invoice, ?Charge $charge, ?RecoveryCause $cause = null): RecoveryCase
    {
        $lines = $this->app->make(LedgerReader::class)->linesOf($invoice);
        $this->assertNotSame([], $lines);
        $cause ??= $charge?->failure_reason === null ? RecoveryCause::NoSavedMethod : RecoveryCause::ofFailure($charge->failure_reason);
        $payer = $this->app->make(LedgerReader::class)->view($invoice)->payer;
        $opening = new OpenRecoveryCaseRequest($lines[0]->type, $lines[0]->for_record, $payer->public_id, array_map(static fn (InvoiceLine $line): string => $line->public_id, $lines), $cause, $charge?->public_id);
        $caseId = $this->opened($opening);
        $this->assertIsString($caseId);
        $case = $this->app->make(RecoveryReader::class)->find($caseId);
        $this->assertInstanceOf(RecoveryCase::class, $case);

        return $case;
    }

    /**
     * What opening a case answers, in a transaction as a follow-up runs.
     *
     * @param  OpenRecoveryCaseRequest  $opening  What it is for.
     */
    protected function opened(OpenRecoveryCaseRequest $opening): string|Refusal
    {
        return DB::transaction(fn (): string|Refusal => $this->app->make(RecoveryCaseRepository::class)->open($opening));
    }

    /**
     * Where a case stands now.
     *
     * @param  RecoveryCase  $case  The case.
     */
    protected function standing(RecoveryCase $case): RecoveryCaseStatus
    {
        return $this->app->make(RecoveryReader::class)->standing($case);
    }

    /**
     * Run the job that sends the steps of sequences, as the scheduler does.
     */
    protected function runSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), fn (): mixed => $this->app->call([new SendDueSequenceSteps, 'handle']));
    }

    /**
     * Run the job that orders the retries due, as the scheduler does, and carry out what it ordered.
     */
    protected function runRetries(): void
    {
        $this->actors->actingAs(FakeActorContext::job(RetryFailedCharges::key()), fn (): mixed => $this->app->call([new RetryFailedCharges, 'handle']));
        $this->work();
    }

    /**
     * Run the job that announces the moments of cases, as the scheduler does.
     */
    protected function runMoments(): void
    {
        $this->actors->actingAs(FakeActorContext::job(AnnounceRecoveryMoments::key()), fn (): mixed => $this->app->call([new AnnounceRecoveryMoments, 'handle']));
    }

    /**
     * The messages of one notice handed to a person, one for each channel, in order.
     *
     * @param  string  $key  The notice's key.
     * @param  Person  $person  The person.
     * @return list<NotificationTarget>
     */
    protected function sentTo(string $key, Person $person): array
    {
        $found = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === $key && $sent['target']->recipient->person?->id === $person->id) {
                $found[] = $sent['target'];
            }
        }

        return $found;
    }

    /**
     * Work the queued jobs of one class, as a worker does, each once.
     *
     * @param  class-string  $class  The job's class.
     */
    protected function workQueued(string $class): void
    {
        foreach (DB::table('jobs')->where('payload', 'like', '%'.str_replace('\\', '\\\\\\\\', $class).'%')->orderBy('id')->get(['id', 'payload']) as $row) {
            $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
            $command = unserialize((string) ($payload['data']['command'] ?? ''));
            DB::table('jobs')->where('id', $row->id)->delete();
            $handle = [$command, 'handle'];
            $this->assertIsCallable($handle);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), fn (): mixed => $this->app->call($handle));
        }
    }

    /**
     * How many hooks of one name the outbox holds about one case.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $caseId  The case's public id.
     */
    protected function hooksOfCase(HookName $name, string $caseId): int
    {
        return $this->hooksAbout($name->value, 'recoveryCaseId', $caseId);
    }

    /**
     * The charges of a case, the oldest first.
     *
     * @param  RecoveryCase  $case  The case.
     * @return list<Charge>
     */
    protected function chargesOf(RecoveryCase $case): array
    {
        return $this->app->make(RecoveryReader::class)->chargesOf($case);
    }

    /**
     * The states of a case's charges, the oldest first.
     *
     * @param  RecoveryCase  $case  The case.
     * @return list<PaymentsChargeState>
     */
    protected function chargeStates(RecoveryCase $case): array
    {
        return array_map(static fn (Charge $charge): PaymentsChargeState => $charge->state, $this->chargesOf($case));
    }
}
