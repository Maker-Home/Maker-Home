<?php

declare(strict_types=1);

namespace App\Services\BillingSwitch;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\PluginState;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * The automatic switch (docs/design.md MIG-16, MIG-14, MIG-7): the work of the hourly job that switches to
 * this system every membership the import source bills that is ready. It decides nothing of its own:
 * {@see BillerSwitchReadiness} decides, with no reason given, and {@see BillerSwitches} switches, under
 * its locks, as an admin's switch with no reason does ({@see BillerSwitches::setAutomatically()}).
 *
 * A membership whose only refusal is that the source has not brought it in the last 15 minutes is
 * refreshed first, its holder brought up to date from the source they are linked to, as the admin's
 * Refresh does, but worked at once in this process ({@see ImportEngine::runNow()}); then it is asked again.
 * No other is refreshed. A refresh that does not finish, because the source cannot be reached or a run of
 * it is at work, ends the work until the next hour. A membership that is not ready is left for a person,
 * and so is one that needs a reason, since the work gives none, and one an admin handed back, which carries
 * the admin's reason, since only a person knows whether its renewal there was started again. Each switch
 * is given the reason {@see self::REASON}.
 *
 * It works only where an admin has turned it on ({@see BillingSwitchSettings::AUTOMATIC_SWITCH_ENABLED}),
 * and that setting is read on a site named production alone (MIG-42). It holds a claim while it works, so
 * a second run meets it and ends at once. A switch already made is not made again, so it is safe to run
 * twice and to stop part way.
 */
final readonly class AutomaticBillerSwitches
{
    /** The reason each automatic switch is given, which the list's row shows. */
    public const string REASON = 'Switched automatically';

    /** The claim a run holds while it works. */
    public const string CLAIM = 'billingSwitch.automaticSwitch';

    /**
     * @param  RuntimeEnvironment  $environment  Whether this is production by name, the only site where the setting is read.
     * @param  SettingsReader  $settings  Whether the automatic switch is turned on.
     * @param  NamedLock  $locks  The run's claim.
     * @param  BillerSwitchReadiness  $readiness  The one decider of a switch.
     * @param  BillerSwitches  $switches  The one step that switches.
     * @param  ImportRuns  $runs  The import sources.
     * @param  ImportLinks  $links  Which source a holder is linked to.
     * @param  ImportEngine  $engine  The refresh of a holder, worked at once.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private RuntimeEnvironment $environment,
        private SettingsReader $settings,
        private NamedLock $locks,
        private BillerSwitchReadiness $readiness,
        private BillerSwitches $switches,
        private ImportRuns $runs,
        private ImportLinks $links,
        private ImportEngine $engine,
        private LoggerInterface $log,
    ) {}

    /**
     * Switch every ready membership the source bills, as far as this hour allows.
     *
     * @return ?array{switched: int, refreshed: int, left: int, stopped: int} How many were switched,
     *                                                                        refreshed and left, and
     *                                                                        whether the run stopped
     *                                                                        early (1) or not (0); null
     *                                                                        where it is off, outside
     *                                                                        production, or a run holds
     *                                                                        the claim.
     */
    public function work(): ?array
    {
        if (! $this->environment->namedProduction() || ! $this->settings->boolean(BillingSwitchSettings::AUTOMATIC_SWITCH_ENABLED)) {
            return null;
        }
        if (! $this->locks->acquireForSession(self::CLAIM, 0.0)) {
            $this->log->info('The automatic switch was left this hour: another run is at work');

            return null;
        }
        try {
            return $this->workAll();
        } finally {
            $this->locks->releaseForSession(self::CLAIM);
        }
    }

    /**
     * Ask each membership the source bills, oldest first, and switch each that is ready.
     *
     * @return array{switched: int, refreshed: int, left: int, stopped: int}
     */
    private function workAll(): array
    {
        $tally = ['switched' => 0, 'refreshed' => 0, 'left' => 0, 'stopped' => 0];
        $memberships = array_values(Membership::query()->where('billed_by', MembershipBiller::ImportSource->value)->orderBy('id')->get()->all());
        foreach ($this->readiness->getDetails($memberships) as $details) {
            $membership = $details->membership;
            if ($membership->biller_reason !== null) {
                $tally['left']++;

                continue;
            }
            $refusals = $this->readiness->refusals($details, null);
            if (self::onlyStale($refusals)) {
                $refreshed = $this->refreshed($membership);
                if ($refreshed === false) {
                    $tally['stopped'] = 1;

                    return $tally;
                }
                if ($refreshed === true) {
                    $tally['refreshed']++;
                    $refusals = $this->readiness->refusals($this->readiness->getDetails([$membership])[$membership->id], null);
                }
            }
            if ($refusals !== []) {
                $tally['left']++;

                continue;
            }
            $switched = $this->switches->setAutomatically($membership, self::REASON);
            if ($switched instanceof Refusal) {
                $this->log->info('A membership was not switched automatically', ['membershipId' => $membership->public_id, 'code' => $switched->code->value]);
                $tally['left']++;

                continue;
            }
            $this->log->info('A membership was switched automatically', ['membershipId' => $membership->public_id]);
            $tally['switched']++;
        }

        return $tally;
    }

    /**
     * Whether the only refusal is that the source has not brought the membership lately.
     *
     * @param  list<Refusal>  $refusals  The refusals, in order.
     */
    private static function onlyStale(array $refusals): bool
    {
        return count($refusals) === 1 && $refusals[0]->code === RefusalCode::SourceRecordStale;
    }

    /**
     * Bring a membership's holder up to date from the source they are linked to, at once.
     *
     * @param  Membership  $membership  The membership.
     * @return ?bool True once the refresh finished; false where the source cannot be reached or a run of it
     *               is at work, which ends the hour; null where the holder is linked to no source in use, which
     *               leaves the membership for a person.
     */
    private function refreshed(Membership $membership): ?bool
    {
        $holder = Person::query()->whereKey($membership->person_id)->first();
        $source = $holder === null ? null : $this->sourceOf($holder);
        if ($holder === null || $source === null) {
            $this->log->info('A membership was not refreshed for the automatic switch: its holder is linked to no source in use', ['membershipId' => $membership->public_id]);

            return null;
        }
        $run = $this->engine->runNow($source, false, $holder, null);
        if ($run instanceof Refusal || $run->state !== ImportRunState::Finished) {
            $this->log->warning('The automatic switch stopped this hour: the source did not answer a refresh', ['plugin' => $source->name(), 'membershipId' => $membership->public_id, 'code' => $run instanceof Refusal ? $run->code->value : $run->state->value]);

            return false;
        }

        return true;
    }

    /**
     * The source in use that a person is linked to, as the admin's Refresh finds it.
     *
     * @param  Person  $person  The person.
     */
    private function sourceOf(Person $person): ?InstalledPlugin
    {
        foreach ($this->runs->sources() as $source) {
            if ($source->recordId !== null && $source->state === PluginState::InUse && $this->links->isLinked($source->recordId, ImportLinkType::Person, $person->id)) {
                return $source;
            }
        }

        return null;
    }
}
