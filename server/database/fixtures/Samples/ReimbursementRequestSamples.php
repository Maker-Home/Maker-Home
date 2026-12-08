<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Services\InstructorPay\ReimbursementRequests;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\System\SystemSettings;

/**
 * The instructors' reimbursement requests of the sample set (docs/design.md INS-9, INS-10): the instructor of
 * the class whose attendance the attendance chapter submits asks to be paid back twice for that class, each
 * with a picture of the receipt, and the sample admin approves the second, so the page of instructor pay shows
 * one waiting and one line of the type reimbursement. It runs after the instructor pay chapters. Where a store
 * of files is not in use the receipts cannot be kept and nothing is made; where the class has a request
 * already nothing is made, so a second load adds nothing.
 */
final readonly class ReimbursementRequestSamples implements SampleChapter
{
    /** The sample member who teaches the class whose attendance is submitted, as the attendance chapter names them. */
    private const int TEACHER = 0;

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
        return 'two reimbursement requests, one waiting and one approved';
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
     * Ask twice on the set's own submitted class and approve the second, where the class has no request yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $class = (new Event)->newQuery()->whereIn('id', $taught)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();
        if (! $class instanceof Event || (new ReimbursementRequest)->newQuery()->where('event_id', $class->id)->exists()) {
            return 0;
        }
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $made = 0;
        foreach ([['Plywood and wood glue for the students', 4250, false], ['Solder and flux', 1800, true]] as [$description, $amount, $approve]) {
            $request = $this->requests->create($teacher, $class, new Money($amount, $currency), $description, [self::receipt()]);
            if (! $request instanceof ReimbursementRequest) {
                return $made;
            }
            $made++;
            if ($approve) {
                $this->requests->approve($request, null, null, ActedBy::person($context->admin()));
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
