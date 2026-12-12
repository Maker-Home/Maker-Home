<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Notifications\SequenceReceivers;
use App\Contracts\SettingsReader;
use App\Models\Items\RecurringItem;
use App\Services\Memberships\MembershipDays;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\PublicId;
use App\Support\System\SystemSettings;

/**
 * Who a step of the sequence that tells a holder to clear a unit tells (docs/design.md SVC-15, NTF-4): the
 * holder of the holding the sequence's claim names, with the unit, where it is, the day it is to be cleared
 * by, the holding's words, the organization's name and the holding's id. The sequence is about one claim of a
 * unit to be cleared ({@see RecurringItemMoments}), so it gives nobody once the holding was renewed since
 * that claim, its unit was found empty, its take was undone, or it no longer stands expired or ended, and
 * the sequence stops there. It reads, and writes nothing.
 */
final readonly class UnitToClearReceivers implements SequenceReceivers
{
    /**
     * @param  RecurringItemMoments  $moments  The claim the sequence is about.
     * @param  RecurringItemReader  $reader  The holding read whole.
     * @param  MembershipDays  $days  Today.
     * @param  SettingsReader  $settings  The organization's name.
     */
    public function __construct(
        private RecurringItemMoments $moments,
        private RecurringItemReader $reader,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The holder, while the unit the claim names is still to be cleared.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subjectId  The claim's public id.
     * @return list<NotificationTarget>
     */
    #[\Override]
    public function getTargets(NotificationSequence $sequence, PublicId $subjectId): array
    {
        $claim = $this->moments->toClearClaim($subjectId->value);
        $holding = $claim === null ? null : $this->reader->holdingsOfKeys([$claim['recurringItemKey']])[0] ?? null;
        if ($claim === null || ! $holding instanceof RecurringItem) {
            return [];
        }
        $view = $this->reader->view($holding);
        $clearBy = $view->details->clearBy($this->days->today());
        if ($view->unit === null || $clearBy === null || $view->details->paidThrough !== $claim['paidThrough']) {
            return [];
        }

        return [new NotificationTarget(Recipient::person($view->holder), [
            'name' => $view->holder->display_name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'service' => $view->words(),
            'unit' => $view->unit->number,
            'location' => $view->unit->location,
            'clearBy' => $clearBy,
            'recurringItemId' => $view->holding->public_id,
        ])];
    }
}
