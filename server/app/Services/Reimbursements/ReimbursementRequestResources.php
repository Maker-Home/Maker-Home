<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestEnd;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Http\Resources\Reimbursements\ReimbursementReceipt as ReceiptResource;
use App\Http\Resources\Reimbursements\ReimbursementRequest as ReimbursementRequestResource;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Ledger\Credit;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PersonEarningReader;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\LedgerReader;
use App\Services\Sessions\SessionRules;
use App\Support\Files\PictureUrls;

/**
 * The answer for each of some reimbursement requests (docs/design.md PAY-74 to PAY-78): its person, its class by
 * its title where it names one, its receipts by the URL of their read, the way it is paid back, where it stands,
 * the treasurer's reason, the line or the credit its approval wrote, whether the line is paid, whether it may be
 * voided now, and the key that ended it, read for a page in a fixed number of statements however many requests
 * it holds.
 */
final readonly class ReimbursementRequestResources
{
    /**
     * @param  ReimbursementRequestReader  $reader  The lines that void the requests' lines and the voids of their credits.
     * @param  PersonEarningReader  $earnings  Whether a request's line is paid.
     * @param  LedgerReader  $ledger  What is left of a request's credit.
     * @param  ReimbursementReceipts  $receipts  The receipts.
     * @param  SessionRules  $rules  What each class is called.
     * @param  IntegrationKeyService  $keys  The key that ended a request.
     * @param  PictureUrls  $addresses  The URL of each receipt.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private PersonEarningReader $earnings,
        private LedgerReader $ledger,
        private ReimbursementReceipts $receipts,
        private SessionRules $rules,
        private IntegrationKeyService $keys,
        private PictureUrls $addresses,
    ) {}

    /**
     * The answer for one request.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public function one(ReimbursementRequest $request): ReimbursementRequestResource
    {
        return $this->of([$request])[0];
    }

    /**
     * The answers for some requests, in the order given.
     *
     * @param  list<ReimbursementRequest>  $requests  The requests.
     * @return list<ReimbursementRequestResource>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->session_id, $requests), static fn (?int $key): bool => $key !== null))))->get()->all());
        $byKey = [];
        foreach ($sessions as $session) {
            $byKey[$session->id] = $session;
        }
        $titles = [];
        foreach ($this->rules->of($sessions) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $earningKeys = array_values(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->earning_id, $requests), static fn (?int $key): bool => $key !== null));
        $creditKeys = array_values(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->credit_id, $requests), static fn (?int $key): bool => $key !== null));
        $lines = [];
        foreach (PersonEarning::query()->whereKey($earningKeys)->get(['id', 'public_id'])->all() as $line) {
            $lines[$line->id] = $line->publicId();
        }
        $credits = [];
        foreach (Credit::query()->whereKey($creditKeys)->get(['id', 'public_id', 'amount', 'payer_person_id'])->all() as $credit) {
            $credits[$credit->id] = $credit;
        }
        $voids = $this->reader->voidsOf($earningKeys);
        $creditVoids = $this->reader->creditVoidsOf($creditKeys);
        $paid = $this->earnings->paymentsOf($earningKeys);
        $creditLeft = $this->ledger->creditLeftOfEach(array_values(array_unique(array_map(static fn (Credit $credit): int => $credit->payer_person_id, $credits))));
        $keyIds = $this->keys->referencesOf(array_map(static fn (ReimbursementRequest $request): ?int => $request->ended_by_integration_key_id, $requests));
        $receipts = $this->receipts->of(array_map(static fn (ReimbursementRequest $request): int => $request->id, $requests));

        return array_map(function (ReimbursementRequest $request) use ($people, $byKey, $titles, $lines, $credits, $voids, $creditVoids, $paid, $creditLeft, $keyIds, $receipts): ReimbursementRequestResource {
            $person = $people->get($request->person_id);
            if (! $person instanceof Person) {
                throw new \LogicException('The person of a reimbursement request is never removed.');
            }
            $lineVoid = $request->earning_id === null ? null : ($voids[$request->earning_id] ?? null);
            $creditVoid = $request->credit_id === null ? null : ($creditVoids[$request->credit_id] ?? null);
            $voided = $lineVoid !== null || $creditVoid !== null;
            $isPaid = $request->earning_id !== null && isset($paid[$request->earning_id]);
            $credit = $request->credit_id === null ? null : ($credits[$request->credit_id] ?? null);
            $creditWhole = $credit !== null && ($creditLeft[$credit->id] ?? 0) === $credit->amount;
            $requestId = $request->publicId();
            $approved = $request->approvedMoney();

            return new ReimbursementRequestResource(
                $requestId,
                Reference::of($person),
                $request->session_id === null ? null : Reference::byId($byKey[$request->session_id]->publicId(), $titles[$request->session_id] ?? ''),
                Money::of($request->money()),
                $request->description,
                $request->approvedMethod() ?? $request->method,
                array_map(fn (ReimbursementReceipt $receipt): ReceiptResource => new ReceiptResource($receipt->publicId(), $this->addresses->ofReimbursementReceipt($requestId, $receipt->publicId()), $receipt->width, $receipt->height), $receipts[$request->id] ?? []),
                ReimbursementRequestState::of($request->ended_as, $voided),
                $request->created_at,
                $request->ended_at,
                $lineVoid->reason ?? $creditVoid->reason ?? $request->end_reason,
                $approved === null ? null : Money::of($approved),
                $request->earning_id === null ? null : ($lines[$request->earning_id] ?? null),
                $credit?->publicId(),
                $isPaid,
                $request->ended_as === ReimbursementRequestEnd::Approved && ! $voided && match ($request->approvedMethod()) {
                    ReimbursementMethod::PaidOut => ! $isPaid,
                    ReimbursementMethod::Credit => $creditWhole,
                    null => false,
                },
                $request->ended_by_integration_key_id === null ? null : ($keyIds[$request->ended_by_integration_key_id] ?? null),
                $request->earning_id === null ? null : ($paid[$request->earning_id] ?? null)?->publicId(),
            );
        }, $requests);
    }
}
