<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\People\PersonRepository;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\RecordNames;

/**
 * Who the notice of a class suggested tells (docs/design.md EVT-17, NTF-5, PRM-5): the holders of the events
 * role, as every notice to a role tells them ({@see RoleHoldersOfEntry}), and, for a suggestion that names an
 * area, the stewards of that area as well ({@see SessionRequestStewards}), each once and never the person who
 * suggested it. Every notice names the area, as {@see Area}: " for" and the area's name, or nothing for a
 * suggestion that names none.
 */
final readonly class ProgramSuggestionReceivers implements NotificationReceivers
{
    /** The parameter that names the area a suggestion belongs to. */
    public const string AREA = 'area';

    /**
     * @param  RoleHoldersOfEntry  $roles  The holders of the events role.
     * @param  SessionRequestReader  $reader  The suggestion the hook names.
     * @param  SessionRequestStewards  $stewards  The stewards of its area.
     * @param  PersonRepository  $people  The person who suggested it.
     * @param  NoticeValues  $values  The values every notice carries.
     * @param  RecordNames  $names  What the suggestion is called.
     */
    public function __construct(
        private RoleHoldersOfEntry $roles,
        private SessionRequestReader $reader,
        private SessionRequestStewards $stewards,
        private PersonRepository $people,
        private NoticeValues $values,
        private RecordNames $names,
    ) {}

    /**
     * The events role's holders and the area's stewards, each with the area named.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $request = $this->reader->find((string) ($hook->ids['sessionRequestId'] ?? ''));
        $area = $request?->area_id === null ? null : Area::query()->whereKey($request->area_id)->first();
        $named = $area === null ? '' : ' for '.$area->name;
        $targets = [];
        $told = [];
        foreach ($this->roles->getTargets($entry, $hook) as $target) {
            $targets[] = new NotificationTarget($target->recipient, [...$target->parameters, self::AREA => $named], $target->secrets);
            if ($target->recipient->person !== null) {
                $told[$target->recipient->person->id] = true;
            }
        }
        if ($request === null) {
            return $targets;
        }
        $about = $this->people->find((string) ($hook->ids['personId'] ?? ''));
        foreach ($this->stewards->of($request) as $steward) {
            if (isset($told[$steward->id]) || $steward->id === $request->person_id) {
                continue;
            }
            $told[$steward->id] = true;
            $targets[] = new NotificationTarget(Recipient::person($steward), [
                ...$this->values->of($steward, $hook),
                RoleHoldersOfEntry::PERSON => $about instanceof Person ? $about->display_name : RoleHoldersOfEntry::NOBODY_NAMED,
                RoleHoldersOfEntry::RECORD => $this->names->shown('sessionRequestId', $request->public_id),
                self::AREA => $named,
            ]);
        }

        return $targets;
    }
}
