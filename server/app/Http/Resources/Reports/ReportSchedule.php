<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Http\Resources\Messages\SharedPlace;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Reports\ReportSchedule as ReportScheduleRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\Notifications\SharedPlace as Place;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A report sent on a schedule (docs/design.md REP-5, REP-7): what, how often, to a role or a shared
 * place, and whether it has outlived its maker, so it sends nothing.
 */
final readonly class ReportSchedule
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $reportKey  The report it sends.
     * @param  ?PublicId  $savedViewId  The saved view whose parameters and group it was made with, copied
     *                                  then, so a later change or removal of the view changes nothing it
     *                                  sends; null for the report with no parameters.
     * @param  ?string  $sort  The order of its report's list it sends, copied from the view; null for the
     *                         list's own.
     * @param  ReportScheduleFrequency  $frequency  How often.
     * @param  ?PublicId  $roleId  The role whose holders it goes to; null for a place.
     * @param  ?SharedPlace  $place  The shared place it is posted to; null for a role.
     * @param  ?PublicId  $madeBy  The person who made it; null where they are no longer on file, or an integration key made it.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  bool  $outlivedMaker  Whether it has outlived its maker, who is no longer on file, is
     *                               suspended, or no longer holds what sending it needs: the permission to
     *                               manage schedules, the report's own and, for a report that holds
     *                               personal data sent to a role, the permission to export it. Such a
     *                               schedule sends nothing until it is removed or its maker holds them again.
     *                               A schedule an integration key made has outlived it once the key is
     *                               revoked, past its end, or no longer holds those. Derived.
     * @param  ?PublicId  $madeByIntegrationKeyId  The integration key that made it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public ?PublicId $savedViewId,
        public ?string $sort,
        public ReportScheduleFrequency $frequency,
        public ?PublicId $roleId,
        public ?SharedPlace $place,
        public ?PublicId $madeBy,
        public \DateTimeInterface $createdAt,
        #[Derived] public bool $outlivedMaker,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $madeByIntegrationKeyId = null,
    ) {}

    /**
     * The answer for a schedule.
     *
     * @param  ReportScheduleRecord  $schedule  The schedule.
     * @param  array{role: ?Role, maker: ?Person, makerKey: ?PublicId, outlivedMaker: bool}  $names  What it names.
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

        $viewId = $schedule->saved_view === null ? null : PublicId::fromText($schedule->saved_view);

        return new self(
            $schedule->publicId(),
            $schedule->report_key,
            $viewId instanceof PublicId ? $viewId : null,
            $schedule->sort,
            $schedule->frequency,
            $names['role']?->publicId(),
            $place,
            $names['maker']?->publicId(),
            $schedule->created_at,
            $names['outlivedMaker'],
            $names['makerKey'],
        );
    }
}
