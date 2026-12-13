<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Documents\DocumentRepository;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Database\Fixtures\Samples\AreaSamples;
use Database\Fixtures\Samples\SampleClock;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of joining online build on (docs/codingStandards.md, Browser tests;
 * docs/design.md MEM-4, MEM-5, D224, D243): a priced plan the public can buy, the agreement that holds
 * memberships, and the development payment plugin in use; a person who signs in and holds no membership;
 * and the status of whoever joined with an address.
 *
 * Each plan, agreement and person has a name of its own. An agreement holds memberships from the day after
 * it is made, so the agreement is made with the clock moved back a day, as the sample set builds its past,
 * and so holds memberships today. It is the one agreement that does: every other that holds memberships is
 * changed to hold none, and the day agreements took effect is set where it is not. Those are the things a
 * call changes for all: the stage's specs run one at a time. The caller sets who is acting.
 */
final readonly class JoiningScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = PaymentPluginUsesFixture::DEVELOPMENT_PLUGIN;

    /**
     * @param  MembershipFixture  $memberships  The plan.
     * @param  SignInPagesFixture  $signIns  A person who signs in.
     * @param  AgreementFixture  $agreements  Makes the agreement, and changes the others.
     * @param  DocumentRepository  $documents  Every agreement.
     * @param  SettingFixture  $settingFixture  Sets the day agreements took effect.
     * @param  SettingsReader  $settings  Whether that day is set.
     * @param  SampleClock  $sampleClock  Moves the clock back a day while the day of the hold is set and the agreement is made.
     * @param  MembershipDays  $days  Today and now.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  SignInAddressRepository  $signInAddresses  Who signs in with an address.
     * @param  MembershipStatuses  $statuses  Where they stand.
     * @param  ConnectionInterface  $database  The transaction the plugin's state is changed in.
     * @param  PaymentPluginUsesFixture  $uses  Gives the plugin a yes in every column of the payment settings.
     */
    public function __construct(
        private MembershipFixture $memberships,
        private SignInPagesFixture $signIns,
        private AgreementFixture $agreements,
        private DocumentRepository $documents,
        private SettingFixture $settingFixture,
        private SettingsReader $settings,
        private SampleClock $sampleClock,
        private MembershipDays $days,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private SignInAddressRepository $signInAddresses,
        private MembershipStatuses $statuses,
        private ConnectionInterface $database,
        private PaymentPluginUsesFixture $uses,
    ) {}

    /**
     * A plan the public can buy, priced and monthly, the agreement that holds memberships today, and the
     * development payment plugin in use where it is on this machine.
     *
     * @return array{planName: string}
     *
     * @throws \LogicException When a part refuses what is made.
     */
    public function plan(): array
    {
        if ($this->settings->text(AgreementsSettings::HOLD_MEMBERSHIPS_FROM) === '') {
            // A hold is set only for a day ahead, so today is set as it was set yesterday.
            $today = $this->days->today();
            $this->sampleClock->moveTo($this->days->now()->modify('-1 day'));
            try {
                $this->settingFixture->set(AgreementsSettings::HOLD_MEMBERSHIPS_FROM, $today);
            } finally {
                $this->sampleClock->release();
            }
        }
        $made = $this->agreementMadeYesterday();
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->documents->every($page, null, true)) as $other) {
            if ($other->id !== $made->id && $other->retired_at === null && $other->signing_holds_memberships_from !== null) {
                $this->agreements->terms($other, array_values(array_filter($other->requiredFor(), static fn (AgreementRequiredFor $use): bool => $use !== AgreementRequiredFor::Membership)), $other->signing_lifetime_days);
            }
        }
        $this->plugin();

        return ['planName' => $this->memberships->plan()->name];
    }

    /**
     * A person who signs in with a password and holds no membership.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string}
     */
    public function personWithSignIn(string $password): array
    {
        return $this->signIns->withPassword($password);
    }

    /**
     * The status now of the person who signs in with an address.
     *
     * @param  string  $email  The address.
     * @return array{status: ?string} Null for nobody, or a person with no status.
     */
    public function statusOf(string $email): array
    {
        $person = $this->signInAddresses->findHolder($email);

        return ['status' => $person === null ? null : $this->statuses->getStatusNow($person)->status?->value];
    }

    /**
     * The agreement that holds memberships, made with the clock a day back, so it holds them from today.
     *
     * @throws \LogicException When it is refused.
     */
    private function agreementMadeYesterday(): Document
    {
        $this->sampleClock->moveTo($this->days->now()->modify('-1 day'));
        try {
            return $this->database->transaction(fn (): Document => $this->agreements->make('Membership agreement', "A sample membership agreement.\nYou keep the rules of the space.", [AgreementRequiredFor::Membership], null));
        } finally {
            $this->sampleClock->release();
        }
    }

    /**
     * The development payment plugin, put in use where it is not, with a yes in every column of the payment
     * settings; nothing where it is not on this machine.
     */
    private function plugin(): void
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::PLUGIN) {
                continue;
            }
            $inUse = $plugin->state === PluginState::InUse ? $plugin : $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));
            if ($inUse instanceof InstalledPlugin) {
                $this->uses->giveEveryYes($inUse);
            }
        }
    }
}
