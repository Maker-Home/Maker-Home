<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestEnd;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Notifications\NotificationEntry;

/**
 * Who is told that their reimbursement request was approved, declined or voided (PAY-76,
 * PAY-77, NTF-1): the person of the request the hook names, at each of their addresses as {@see PersonOfHook} tells
 * a person, with what it was for
 * and, for an approval, the amount approved, the way it reaches them and the link to their Billing, or, for a
 * decline or a void, the treasurer's reason. Nobody is told where the request does not stand as the hook says.
 */
final readonly class PersonOfReimbursementRequest implements NotificationReceivers
{
    /** The parameter that gives the amount approved. */
    public const string AMOUNT = 'amount';

    /** The parameter that says what it was for. */
    public const string WHAT = 'what';

    /** The parameter that says the way it reaches the person, in a sentence. */
    public const string WAY = 'way';

    /** The parameter that gives the link to Billing. */
    public const string LINK = 'link';

    /** The parameter that gives the treasurer's reason. */
    public const string REASON = 'reason';

    /** The path of Billing on the frontend. */
    public const string BILLING_PATH = FrontendPaths::PORTAL_PAYMENTS;

    /**
     * @param  ReimbursementRequestReader  $reader  The request, the line that voids its line and the void of its credit.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     * @param  PersonOfHook  $person  Tells the person at each of their addresses.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private FrontendHome $frontendHome,
        private NoticeValues $values,
        private PersonOfHook $person,
    ) {}

    /**
     * The request's person, where it still stands as the hook says.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no request.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $requestId = $hook->ids['reimbursementRequestId'] ?? throw new \LogicException("The hook {$hook->name->value} names no reimbursement request, so the notification {$entry->key} has nobody to tell.");
        $request = $this->reader->find((string) $requestId);
        if ($request === null) {
            return [];
        }
        $lineVoid = $request->earning_id === null ? null : ($this->reader->voidsOf([$request->earning_id])[$request->earning_id] ?? null);
        $creditVoid = $request->credit_id === null ? null : ($this->reader->creditVoidsOf([$request->credit_id])[$request->credit_id] ?? null);
        $voided = $lineVoid !== null || $creditVoid !== null;
        $stands = match ($hook->name) {
            HookName::ReimbursementRequestApproved => $request->ended_as === ReimbursementRequestEnd::Approved && ! $voided,
            HookName::ReimbursementRequestDeclined => $request->ended_as === ReimbursementRequestEnd::Declined,
            default => $voided,
        };
        $person = Person::query()->whereKey($request->person_id)->first();
        if (! $stands || $person === null) {
            return [];
        }
        $values = [self::WHAT => $request->description];
        $approved = $request->approvedMoney();
        if ($hook->name === HookName::ReimbursementRequestApproved && $approved !== null) {
            $values[self::AMOUNT] = LedgerAmounts::words($approved);
            $values[self::WAY] = $request->approvedMethod() === ReimbursementMethod::Credit
                ? 'It is credit on your account, taken off your next purchase or dues.'
                : 'It will be paid to you by check, cash or transfer.';
            $values[self::LINK] = FrontendLinks::of($this->frontendHome)->to(self::BILLING_PATH);
        } else {
            $values[self::REASON] = (string) ($lineVoid->reason ?? $creditVoid->reason ?? $request->end_reason);
        }

        return $this->person->of($person, [...$this->values->of($person, $hook), ...$values]);
    }
}
