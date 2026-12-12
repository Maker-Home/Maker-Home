<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PluginState;
use App\Models\Memberships\Membership;
use App\Services\Imports\ImportedMembershipRecords;
use App\Services\Imports\ImportLinks;
use App\Services\Imports\ImportRuns;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser spec of the Billing switch page builds on (docs/codingStandards.md, Browser tests;
 * docs/design.md MIG-14, MIG-16, MIG-29): a member the import source bills by hand, paid there through
 * tomorrow, whose payer holds a saved card here, and whom a refresh from the source brought just now and
 * finished, with no run of the source waiting or running, so the member's row is ready to switch; and one
 * like them whose source still renews automatically, whose row is not. The refresh is recorded as a
 * finished run, never run: the stage reaches no source, and a refresh itself is held by the feature tests.
 *
 * An import source on this machine is put in use where none is, the first by name; its own settings are
 * not set, so it reads nothing. The development payment plugin gives the card's plugin. Every write a
 * run makes is made as the import. The caller sets who is acting otherwise, as with {@see PersonFixture}.
 */
final readonly class BillingSwitchScreensFixture
{
    /**
     * @param  PersonFixture  $people  The member.
     * @param  MembershipFixture  $memberships  The plan and the days.
     * @param  ShadowBillingFixture  $shadow  The membership the source bills, with its span paid there.
     * @param  PaymentsFixture  $payments  The saved card.
     * @param  PaymentPluginUsesFixture  $uses  The development payment plugin, in use.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the import source in use.
     * @param  ImportLinks  $links  Links the membership to the source's record of it.
     * @param  ImportedMembershipRecords  $records  Keeps what the source says of that record.
     * @param  ImportRuns  $runs  Records the finished refresh.
     * @param  ActorContext  $actors  Acts as the import for its writes.
     * @param  ConnectionInterface  $database  The transactions the writes run in.
     */
    public function __construct(
        private PersonFixture $people,
        private MembershipFixture $memberships,
        private ShadowBillingFixture $shadow,
        private PaymentsFixture $payments,
        private PaymentPluginUsesFixture $uses,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private ImportLinks $links,
        private ImportedMembershipRecords $records,
        private ImportRuns $runs,
        private ActorContext $actors,
        private ConnectionInterface $database,
    ) {}

    /**
     * A member ready to switch to billing here, and one the source still renews automatically, whom the list
     * gives that reason; each refreshed just now, with a saved card, and named as the list shows them.
     *
     * @return array{membership: Membership, memberName: string, stillRenews: Membership, stillRenewsName: string}
     *
     * @throws \LogicException When no import source or no development payment plugin is on this machine, or a part refuses what is made.
     */
    public function ground(): array
    {
        $source = $this->source();
        [$ready, $readyName] = $this->member($source, false);
        [$stillRenews, $stillRenewsName] = $this->member($source, true);

        return ['membership' => $ready, 'memberName' => $readyName, 'stillRenews' => $stillRenews, 'stillRenewsName' => $stillRenewsName];
    }

    /**
     * A member the source bills, paid there through tomorrow, whose payer holds a saved card here and was
     * refreshed from the source just now.
     *
     * @param  InstalledPlugin  $source  The import source.
     * @param  bool  $renews  Whether the source says it renews automatically.
     * @return array{0: Membership, 1: string} The membership, and its member's name as the list shows it.
     *
     * @throws \LogicException When a part refuses what is made.
     */
    private function member(InstalledPlugin $source, bool $renews): array
    {
        $person = $this->people->person();
        $startsOn = $this->memberships->day(-30);
        $paidThrough = $this->memberships->day(1);
        $membership = $this->shadow->sourceMembership($person, $this->memberships->plan(), $startsOn, $paidThrough);
        $sourceId = $source->recordId ?? throw new \LogicException('An import source in use has a record.');
        $externalId = 'member-'.$membership->public_id;
        $personReference = 'contact-'.$person->public_id;
        $this->asImport(function () use ($sourceId, $externalId, $personReference, $membership, $startsOn, $paidThrough, $renews): true {
            $this->database->transaction(fn (): mixed => $this->links->linkMembership($sourceId, $externalId, $membership->id, $personReference));
            $this->records->keep($sourceId, new ImportedMembership($externalId, $personReference, 'level-1', $startsOn, $paidThrough, null, true, true, null, $renews));

            return true;
        });
        $this->payments->savedMethod($person, $this->paymentPlugin(), new SavedPaymentMethod('screens-card-'.$person->public_id, PaymentMethodType::Card, 'Visa', '4242'));
        $run = $this->asImport(fn (): ImportRunRecord|Refusal => $this->runs->start($source, false, $person, null, false));
        if ($run instanceof Refusal) {
            throw new \LogicException("The sample refresh was refused: {$run->devMessage}");
        }
        $this->asImport(fn (): ImportRunRecord => $this->runs->finish($run, new ImportTally, [], null));

        return [$membership, $person->display_name];
    }

    /**
     * An import source in use: the first in use, or the first on this machine put in use.
     *
     * @throws \LogicException When none is on this machine, or it cannot be put in use.
     */
    private function source(): InstalledPlugin
    {
        $candidates = array_values(array_filter($this->registry->installed(), static fn (InstalledPlugin $plugin): bool => $plugin->manifest->capability === Capability::ImportSourceInterface));
        foreach ($candidates as $plugin) {
            if ($plugin->state === PluginState::InUse) {
                return $plugin;
            }
        }
        $first = $candidates[0] ?? throw new \LogicException('No import source is on this machine.');
        $inUse = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($first, PluginState::InUse));
        if ($inUse instanceof Refusal) {
            throw new \LogicException("The import source could not be put in use: {$inUse->devMessage}");
        }

        return $inUse;
    }

    /**
     * The development payment plugin, in use with a yes in every column.
     *
     * @throws \LogicException When it is not on this machine.
     */
    private function paymentPlugin(): InstalledPlugin
    {
        $this->uses->development() ?: throw new \LogicException('The development payment plugin is not on this machine.');
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability === Capability::PaymentInterface && $plugin->manifest->name === PaymentPluginUsesFixture::DEVELOPMENT_PLUGIN) {
                return $plugin;
            }
        }

        throw new \LogicException('The development payment plugin is not on this machine.');
    }

    /**
     * Do some work as an import run does it.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asImport(\Closure $work): mixed
    {
        return $this->actors->actingAs(new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import'), $work);
    }
}
