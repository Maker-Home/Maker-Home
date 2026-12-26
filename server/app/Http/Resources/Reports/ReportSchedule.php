<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Http\Resources\Messages\TransportDestination;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Reports\ReportSchedule as ReportScheduleRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Notifications\TransportDestination as DestinationValue;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A report sent on a schedule (REP-5, REP-7): what, how often, to a role or a shared destination, and whether
 * it has outlived its maker, so it sends nothing.
 */
#[Example(['id' => 'Bs5kD8tL', 'reportKey' => 'membershipCounts', 'savedViewId' => null, 'sort' => null, 'frequency' => 'weekly', 'roleId' => 'Lt4wQ9zN', 'madeBy' => 'Wd8fJ5kE', 'createdAt' => '2030-01-15T14:05:00Z', 'outlivedMaker' => false])]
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
     * @param  ?PublicId  $roleId  The role whose holders it goes to; null for a destination.
     * @param  ?TransportDestination  $destination  The destination it is posted to; null for a role.
     * @param  ?PublicId  $madeBy  The person who made it; null where they are gone from file, or an integration key made it.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  bool  $outlivedMaker  Whether it has outlived its maker, who is gone from file, is
     *                               suspended, or has lost what sending it needs: the permission to
     *                               manage schedules, the report's own and, for a report that holds
     *                               personal data sent to a role, the permission to export it. Such a
     *                               schedule sends nothing until it is removed or its maker holds them again.
     *                               A schedule an integration key made has outlived it once the key is
     *                               revoked, past its end, or has lost those. Derived.
     * @param  ?Reference  $madeByIntegrationKey  The integration key that made it, where a key did; null where a person did.
     */
    public function __construct(
        public PublicId $id,
        public string $reportKey,
        public ?PublicId $savedViewId,
        public ?string $sort,
        public ReportScheduleFrequency $frequency,
        public ?PublicId $roleId,
        public ?TransportDestination $destination,
        public ?PublicId $madeBy,
        public \DateTimeInterface $createdAt,
        #[Derived] public bool $outlivedMaker,
        #[References('integrationKey')] public ?Reference $madeByIntegrationKey = null,
    ) {}

    /**
     * The answer for a schedule.
     *
     * @param  array{role: ?Role, maker: ?Person, makerKey: ?Reference, outlivedMaker: bool}  $names  What it names.
     */
    public static function of(ReportScheduleRecord $schedule, array $names): self
    {
        $destination = null;
        if ($schedule->destination !== null && $schedule->destination_plugin !== null) {
            $pluginId = PublicId::fromText($schedule->destination_plugin);
            if (! $pluginId instanceof Refusal) {
                $destination = TransportDestination::of(new DestinationValue($pluginId, $schedule->destination));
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
            $destination,
            $names['maker']?->publicId(),
            $schedule->created_at,
            $names['outlivedMaker'],
            $names['makerKey'],
        );
    }
}
