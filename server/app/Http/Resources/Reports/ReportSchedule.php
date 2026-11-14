<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Reports\ReportScheduleFrequency;
use App\Http\Resources\Messages\SharedPlace;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Reports\ReportSchedule as ReportScheduleRecord;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Support\Notifications\SharedPlace as Place;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A report sent on a schedule (docs/design.md REP-5): what, how often, and to a role or a shared place.
 */
final readonly class ReportSchedule
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $reportKey  The report it sends.
     * @param  ?PublicId  $savedViewId  The saved view it sends; null for the report with no parameters.
     * @param  ReportScheduleFrequency  $frequency  How often.
     * @param  ?PublicId  $roleId  The role whose holders it goes to; null for a place.
     * @param  ?SharedPlace  $place  The shared place it is posted to; null for a role.
     * @param  ?PublicId  $madeBy  The person who made it; null where they are no longer on file.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public ?PublicId $savedViewId,
        public ReportScheduleFrequency $frequency,
        public ?PublicId $roleId,
        public ?SharedPlace $place,
        public ?PublicId $madeBy,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for a schedule.
     *
     * @param  ReportScheduleRecord  $schedule  The schedule.
     * @param  array{view: ?SavedViewRecord, role: ?Role, maker: ?Person}  $names  What it names.
     */
    public static function of(ReportScheduleRecord $schedule, array $names): self
    {
        $place = null;
        if ($schedule->place !== null && $schedule->place_plugin !== null) {
            $pluginId = PublicId::fromText($schedule->place_plugin);
            if (! $pluginId instanceof Refusal) {
                $place = SharedPlace::of(new Place($pluginId, $schedule->place));
            }
        }

        return new self(
            $schedule->publicId(),
            $schedule->report_key,
            $names['view']?->publicId(),
            $schedule->frequency,
            $names['role']?->publicId(),
            $place,
            $names['maker']?->publicId(),
            $schedule->created_at,
        );
    }
}
