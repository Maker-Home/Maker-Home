<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginFaultType;
use App\Support\Api\StandardRefusals;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * An import source as the core is handed it (docs/design.md INT-11): every call goes through the guard,
 * and a type it does not declare, a read of changes from one that does not read them, or an outline from
 * one that gives none or of a type that has none, is refused before the plugin is asked.
 *
 * It is the one door to a source's write of its roll (MIG-42, OPS-6): the plugin is never handed to the
 * core as its writer by any other way. A write is refused with `realSystemInDevelopment` before the plugin
 * is asked, so before any request is built, unless this process runs in production by the one switch that
 * decides it, `MH_ENVIRONMENT` as it is set ({@see RuntimeEnvironment::namedProduction()}), being
 * exactly `production`: a developer's machine, a test run, and a host whose name is unset, empty or not
 * one the system knows never write, whatever the plugin's settings hold, and no setting, flag or command
 * changes that. It is refused the same way where the site uses the
 * plugin in its dev mode of reading alone. In production a write is refused with `unavailable`, before
 * the plugin is asked, while the setting that turns writing on ({@see BillingSwitchSettings::WRITES_ENABLED})
 * is off, read again on every write, so turning it off stops a run already at work at its next write
 * and holds every caller. The record a write by an email address would be made to is found first through
 * the same door ({@see findMembership()}), refused the same ways, so its caller can check it before anything
 * is written. A refusal the plugin gives a write is its fault (INT-11) and is
 * recorded against it once, naming the person by their id: an hourly job that meets the same refusal of
 * the same person each hour records it once; one that it cannot be reached or has no key to write is
 * recorded once while the same words hold.
 */
final readonly class GuardedImportSourcePlugin implements ImportSourceInterface
{
    /** The action of a write of the roll, as its faults name it. */
    public const string WRITE_ACTION = 'importSourceInterface.writeMembership';

    /** The action of the finding of a write's record, as the guard's own faults of it name it. */
    public const string FIND_ACTION = 'importSourceInterface.findMembership';

    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  ImportSourceInterface  $inner  The plugin itself.
     * @param  RuntimeEnvironment  $environment  Which environment this process runs in: a write is made in production alone.
     * @param  PluginFaults  $faults  Records the plugin's refusal of a write as its fault.
     * @param  SettingsReader  $settings  Whether writing is turned on, read on every write.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private ImportSourceInterface $inner,
        private RuntimeEnvironment $environment,
        private PluginFaults $faults,
        private SettingsReader $settings,
    ) {}

    /**
     * Which plugin it is, for what it declares and its name.
     */
    public function plugin(): InstalledPlugin
    {
        return $this->plugin;
    }

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'importSourceInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Fetch one page, guarded.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function fetch(ImportRequest $request): ImportPage|Refusal
    {
        if (! $this->plugin->can($request->type->ability())) {
            return StandardRefusals::invalidArgument(['type' => "The source does not read {$request->type->value}."]);
        }
        if ($request->changedSince !== null && ! $this->plugin->can(ImportSourceAbility::ReadsChangesSince)) {
            return StandardRefusals::invalidArgument(['changedSince' => 'The source does not read only what changed.']);
        }
        if ($request->outline && (! $this->plugin->can(ImportSourceAbility::ReadsOutlines) || ! in_array($request->type, [ImportType::Invoices, ImportType::Payments, ImportType::Events], true))) {
            return StandardRefusals::invalidArgument(['outline' => "The source gives no outline of {$request->type->value}."]);
        }

        return $this->guard->call($this->plugin, 'importSourceInterface.fetch', fn (): ImportPage|Refusal => $this->inner->fetch($request), static fn (mixed $answer): bool => $answer instanceof ImportPage);
    }

    /**
     * The source's id of the record a write would be made to, found as the write finds it and with
     * nothing written, guarded, in production alone and while writing is on.
     *
     * @param  RollWrite  $write  The write, and how its record is found.
     * @param  string  $personId  The public id of the person here the write is about, which a fault of it names; it is never sent.
     * @return string|Refusal|null The record's id; null where none is found; a refusal as {@see writeMembership()} gives one.
     *
     * @throws \LogicException When the plugin does not declare that it writes the roll.
     */
    public function findMembership(RollWrite $write, string $personId): string|Refusal|null
    {
        $refused = $this->refusedHere();
        if ($refused !== null) {
            return $refused;
        }
        $inner = $this->demand(ImportSourceAbility::WritesMemberships, MembershipRollWriter::class);
        $own = null;
        /** @var string|Refusal|null $answer */
        $answer = $this->guard->call(
            $this->plugin,
            self::FIND_ACTION,
            static function () use ($inner, $write, &$own): string|Refusal|null {
                $own = $inner->findMembership($write);

                return $own;
            },
            static fn (mixed $answer): bool => $answer === null || (is_string($answer) && $answer !== ''),
        );
        if ($answer instanceof Refusal && $answer === $own) {
            $this->recordRefusal($answer, $personId);
        }

        return $answer;
    }

    /**
     * Write one person's record at the source, guarded, in production alone and while writing is on. Its
     * late answer is kept, since the source acted.
     *
     * @param  RollWrite  $write  What the record should show.
     * @param  string  $personId  The public id of the person here the write is about, which a fault of it names; it is never sent.
     * @return RollWritten|Refusal A refusal with code `realSystemInDevelopment` outside production or where
     *                             the site uses the plugin in its dev mode, and `unavailable` while writing
     *                             is turned off, before the plugin is asked; the plugin's own refusal,
     *                             recorded as its fault; `unavailable` for a fault.
     *
     * @throws \LogicException When the plugin does not declare that it writes the roll.
     */
    public function writeMembership(RollWrite $write, string $personId): RollWritten|Refusal
    {
        $refused = $this->refusedHere();
        if ($refused !== null) {
            return $refused;
        }
        $inner = $this->demand(ImportSourceAbility::WritesMemberships, MembershipRollWriter::class);
        $own = null;
        /** @var RollWritten|Refusal $answer */
        $answer = $this->guard->call(
            $this->plugin,
            self::WRITE_ACTION,
            static function () use ($inner, $write, &$own): RollWritten|Refusal {
                $own = $inner->writeMembership($write);

                return $own;
            },
            static fn (mixed $answer): bool => $answer instanceof RollWritten,
            keepLateAnswer: true,
        );
        if ($answer instanceof Refusal && $answer === $own) {
            $this->recordRefusal($answer, $personId);
        }

        return $answer;
    }

    /**
     * Why a write, or the finding of its record, is not asked of the plugin here and now; null where it
     * may be.
     */
    private function refusedHere(): ?Refusal
    {
        // OPS-6, MIG-42: the variable as it is set, exactly `production`; an unset or unknown name, which
        // the parsed environment takes for production, never writes.
        if (! $this->environment->namedProduction() || $this->plugin->readsOnlyInDevMode) {
            return new Refusal(
                RefusalCode::RealSystemInDevelopment,
                "The {$this->plugin->name()} plugin does not write to its outside system on this site.",
                'A write of the import source\'s roll is made in production alone (OPS-6, MIG-42).',
            );
        }
        // Read on every write, so a run at work stops sending at its next write once it is turned off.
        if (! $this->settings->boolean(BillingSwitchSettings::WRITES_ENABLED)) {
            return new Refusal(
                RefusalCode::Unavailable,
                'Writing the old system\'s member roll is turned off.',
                'The setting '.BillingSwitchSettings::WRITES_ENABLED.' turns writing of the import source\'s roll on (MIG-42).',
            );
        }

        return null;
    }

    /**
     * Record the plugin's own refusal of a write as its fault, once: one about the person, which names
     * them by their id and never by an address or a name, only where no fault of the plugin's says it
     * already; one that the source cannot be reached or has no key to write, which is about no person,
     * only where the plugin's last fault of a write says otherwise.
     *
     * @param  Refusal  $refusal  The plugin's refusal.
     * @param  string  $personId  The public id of the person the write was about.
     */
    private function recordRefusal(Refusal $refusal, string $personId): void
    {
        $refused = 'It refused with code '.$refusal->code->value.'. '.$refusal->message;
        if ($refusal->code === RefusalCode::Unavailable) {
            if ($this->faults->latestSummary($this->plugin, self::WRITE_ACTION) !== mb_substr($refused, 0, PluginFaults::SUMMARY_MAX_LENGTH)) {
                $this->faults->record($this->plugin, self::WRITE_ACTION, PluginFaultType::Nonsense, $refused);
            }

            return;
        }
        $summary = "For person {$personId}: {$refused}";
        if (! $this->faults->has($this->plugin, self::WRITE_ACTION, $summary)) {
            $this->faults->record($this->plugin, self::WRITE_ACTION, PluginFaultType::Nonsense, $summary);
        }
    }

    /**
     * The plugin as the PHP interface of an ability's calls, stopping a call to an ability it does not
     * declare: the core asks before it relies on one.
     *
     * @template TAbility of object
     *
     * @param  ImportSourceAbility  $ability  The ability.
     * @param  class-string<TAbility>  $interface  The PHP interface of its calls.
     * @return TAbility
     *
     * @throws \LogicException When it is not declared, or the plugin does not implement the ability's PHP interface.
     */
    private function demand(ImportSourceAbility $ability, string $interface): object
    {
        if (! $this->plugin->can($ability) || ! $this->inner instanceof $interface) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare {$ability->value}; ask before relying on it.");
        }

        return $this->inner;
    }
}
