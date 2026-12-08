<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\InstructorPay\ReimbursementRequestState;
use App\Http\Resources\InstructorPay\ReimbursementReceipt as ReceiptAnswer;
use App\Http\Resources\InstructorPay\ReimbursementRequest as Answer;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\ReimbursementReceipt;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Files\PictureAddresses;

/**
 * The answer for each of some reimbursement requests (docs/design.md INS-9 to INS-12): its instructor, its
 * class by its title, its receipts by the URL of their read, where it stands, the treasurer's reason, the
 * line its approval wrote and the key that ended it, read for a page in a fixed number of statements however
 * many requests it holds.
 */
final readonly class ReimbursementRequestAnswers
{
    /**
     * @param  ReimbursementRequestReader  $reader  The lines that void the requests' lines.
     * @param  ReimbursementReceipts  $receipts  The receipts.
     * @param  EventRules  $rules  What each class is called.
     * @param  IntegrationKeyService  $keys  The key that ended a request.
     * @param  PictureAddresses  $addresses  The URL of each receipt.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private ReimbursementReceipts $receipts,
        private EventRules $rules,
        private IntegrationKeyService $keys,
        private PictureAddresses $addresses,
    ) {}

    /**
     * The answer for one request.
     *
     * @param  ReimbursementRequest  $request  The request.
     */
    public function one(ReimbursementRequest $request): Answer
    {
        return $this->of([$request])[0];
    }

    /**
     * The answers for some requests, in the order given.
     *
     * @param  list<ReimbursementRequest>  $requests  The requests.
     * @return list<Answer>
     */
    public function of(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->event_id, $requests))))->get()->all());
        $byKey = [];
        foreach ($events as $event) {
            $byKey[$event->id] = $event;
        }
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $earningKeys = array_values(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->earning_id, $requests), static fn (?int $key): bool => $key !== null));
        $lines = [];
        foreach (InstructorEarning::query()->whereKey($earningKeys)->get(['id', 'public_id'])->all() as $line) {
            $lines[$line->id] = $line->publicId();
        }
        $voids = $this->reader->voidsOf($earningKeys);
        $keyIds = $this->keys->referencesOf(array_map(static fn (ReimbursementRequest $request): ?int => $request->ended_by_integration_key_id, $requests));
        $receipts = $this->receipts->of(array_map(static fn (ReimbursementRequest $request): int => $request->id, $requests));

        return array_map(function (ReimbursementRequest $request) use ($people, $byKey, $titles, $lines, $voids, $keyIds, $receipts): Answer {
            $person = $people->get($request->person_id);
            if (! $person instanceof Person) {
                throw new \LogicException('The instructor of a reimbursement request is never removed.');
            }
            $void = $request->earning_id === null ? null : ($voids[$request->earning_id] ?? null);
            $requestId = $request->publicId();
            $approved = $request->approvedMoney();

            return new Answer(
                $requestId,
                Reference::of($person),
                Reference::byId($byKey[$request->event_id]->publicId(), $titles[$request->event_id] ?? ''),
                Money::of($request->money()),
                $request->description,
                array_map(fn (ReimbursementReceipt $receipt): ReceiptAnswer => new ReceiptAnswer($receipt->publicId(), $this->addresses->ofReimbursementReceipt($requestId, $receipt->publicId()), $receipt->width, $receipt->height), $receipts[$request->id] ?? []),
                ReimbursementRequestState::of($request->ended_as, $void !== null),
                $request->created_at,
                $request->ended_at,
                $void->reason ?? $request->end_reason,
                $approved === null ? null : Money::of($approved),
                $request->earning_id === null ? null : ($lines[$request->earning_id] ?? null),
                $request->ended_by_integration_key_id === null ? null : ($keyIds[$request->ended_by_integration_key_id] ?? null),
            );
        }, $requests);
    }
}
