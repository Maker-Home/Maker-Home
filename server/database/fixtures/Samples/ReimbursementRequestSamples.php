<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\Reimbursements\ReimbursementMethod;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\System\SystemSettings;

/**
 * The reimbursement requests of the sample set (docs/design.md PAY-74 to PAY-76): the instructor of the class
 * whose attendance the attendance chapter submits asks to be paid back twice for that class, paid out, and the
 * sample admin approves the second, so the page of instructor pay shows one waiting and one line of the type
 * reimbursement. Three members ask from Billing, naming no class: one paid out, which the admin approves, so the
 * page Reimbursements has a person to pay; one as credit, which waits; and one as credit, which the admin
 * approves, so a credit stands on that member's Billing. Each has a picture of the receipt. It runs after the
 * instructor pay chapters. Where a store of files is not in use the receipts cannot be kept and nothing is made;
 * where the class has a request already, or the first member has one that names no class, that part is not made
 * again, so a second load adds nothing.
 */
final readonly class ReimbursementRequestSamples implements SampleChapter
{
    /** The sample member who teaches the class whose attendance is submitted, as the attendance chapter names them. */
    private const int TEACHER = 0;

    /** What three sample members ask from Billing: by their place among the sample people, what it was for, the amount, the way, and whether the admin approves it. */
    private const array FROM_BILLING = [
        [1, 'Filament for the 3D printers', 2899, ReimbursementMethod::PaidOut, true],
        [2, 'Shop vacuum bags and filters', 1599, ReimbursementMethod::Credit, false],
        [3, 'Replacement blade for the bandsaw', 3450, ReimbursementMethod::Credit, true],
    ];

    /**
     * @param  ReimbursementRequests  $requests  Makes and approves the requests.
     * @param  SettingsReader  $settings  The organization's currency.
     */
    public function __construct(private ReimbursementRequests $requests, private SettingsReader $settings) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'reimbursementRequests';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'five reimbursement requests: two on a class, three from Billing, paid out and as credit';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Ask twice on the set's own submitted class and approve the second, where the class has no request yet; and
     * ask three times from Billing, where the first member has no request that names no class yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return $this->onClass($context) + $this->fromBilling($context);
    }

    /**
     * Ask three times from Billing, naming no class, and approve those the list says, where the first member has
     * no such request yet.
     *
     * @param  SampleContext  $context  The load.
     */
    private function fromBilling(SampleContext $context): int
    {
        $first = $context->people[self::FROM_BILLING[0][0]] ?? null;
        if ($first === null || (new ReimbursementRequest)->newQuery()->where('person_id', $first->id)->whereNull('session_id')->exists()) {
            return 0;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $made = 0;
        foreach (self::FROM_BILLING as [$place, $description, $amount, $method, $approve]) {
            $person = $context->people[$place] ?? null;
            if ($person === null) {
                continue;
            }
            $request = $this->requests->create($person, null, new Money($amount, $currency), $description, $method, [self::receipt()]);
            if (! $request instanceof ReimbursementRequest) {
                return $made;
            }
            $made++;
            if ($approve) {
                $this->requests->approve($request, null, null, null, ActedBy::person($context->admin()));
            }
        }

        return $made;
    }

    /**
     * Ask twice on the set's own submitted class and approve the second, where the class has no request yet.
     *
     * @param  SampleContext  $context  The load.
     */
    private function onClass(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $taught = (new SessionInstructor)->newQuery()->where('person_id', $teacher->id)->select('session_id');
        $session = (new Session)->newQuery()->whereIn('id', $taught)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();
        if (! $session instanceof Session || (new ReimbursementRequest)->newQuery()->where('session_id', $session->id)->exists()) {
            return 0;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $made = 0;
        foreach ([['Plywood and wood glue for the students', 4250, false], ['Solder and flux', 1800, true]] as [$description, $amount, $approve]) {
            $request = $this->requests->create($teacher, $session->public_id, new Money($amount, $currency), $description, ReimbursementMethod::PaidOut, [self::receipt()]);
            if (! $request instanceof ReimbursementRequest) {
                return $made;
            }
            $made++;
            if ($approve) {
                $this->requests->approve($request, null, null, null, ActedBy::person($context->admin()));
            }
        }

        return $made;
    }

    /**
     * A picture of a receipt: the sample set's photo, as a receipt photographed.
     */
    private static function receipt(): \SplTempFileObject
    {
        $picture = new \SplTempFileObject;
        $picture->fwrite((string) base64_decode(SampleSetWords::PRIVATE_PHOTO_BASE64, true));
        $picture->rewind();

        return $picture;
    }
}
