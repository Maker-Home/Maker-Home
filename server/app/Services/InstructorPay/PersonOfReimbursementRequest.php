<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\InstructorPay\ReimbursementRequestEnd;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\System\SystemSettings;

/**
 * Who is told that their reimbursement request was approved, declined or voided (docs/design.md INS-10,
 * INS-11, NTF-1): the instructor of the request the hook names, by the channels they chose, with the class's
 * title and, for an approval, the amount approved and the link to Your pay, or, for a decline or a void, the
 * treasurer's reason. Nobody is told where the request no longer stands as the hook says.
 */
final readonly class PersonOfReimbursementRequest implements NotificationReceivers
{
    /** The parameter that gives the amount approved. */
    public const string AMOUNT = 'amount';

    /** The parameter that names the class. */
    public const string COURSE = 'course';

    /** The parameter that gives the link to Your pay. */
    public const string LINK = 'link';

    /** The parameter that gives the treasurer's reason. */
    public const string REASON = 'reason';

    /** The path of Your pay on the frontend. */
    public const string PAY_PATH = '/portal/teaching/pay';

    /**
     * @param  ReimbursementRequestReader  $reader  The request, and the line that voids its line.
     * @param  EventRules  $rules  What the class is called.
     * @param  SettingsReader  $settings  The frontend's address.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private EventRules $rules,
        private SettingsReader $settings,
        private NoticeValues $values,
    ) {}

    /**
     * The request's instructor, where it still stands as the hook says.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no request.
     */
    #[\Override]
    public function targets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $requestId = $hook->ids['reimbursementRequestId'] ?? throw new \LogicException("The hook {$hook->name->value} names no reimbursement request, so the notification {$entry->key} has nobody to tell.");
        $request = $this->reader->find((string) $requestId);
        if ($request === null) {
            return [];
        }
        $void = $request->earning_id === null ? null : ($this->reader->voidsOf([$request->earning_id])[$request->earning_id] ?? null);
        $stands = match ($hook->name) {
            HookName::ReimbursementRequestApproved => $request->ended_as === ReimbursementRequestEnd::Approved && $void === null,
            HookName::ReimbursementRequestDeclined => $request->ended_as === ReimbursementRequestEnd::Declined,
            default => $void !== null,
        };
        $person = Person::query()->whereKey($request->person_id)->first();
        $event = Event::query()->whereKey($request->event_id)->first();
        if (! $stands || $person === null || $event === null) {
            return [];
        }
        $values = [self::COURSE => $this->rules->of([$event])[$event->id]->title ?? ''];
        $approved = $request->approvedMoney();
        if ($hook->name === HookName::ReimbursementRequestApproved && $approved !== null) {
            $values[self::AMOUNT] = LedgerAmounts::words($approved);
            $values[self::LINK] = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/').self::PAY_PATH;
        } else {
            $values[self::REASON] = (string) ($void->reason ?? $request->end_reason);
        }

        return [new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values])];
    }
}
