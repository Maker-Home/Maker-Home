<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutOutcome;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutStart;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentPluginUses;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Database\Fixtures\PaymentPluginUsesFixture;
use Illuminate\Database\ConnectionInterface;

/**
 * A chapter of the sample set: a saved card for the sample member and for each sample member who pays by
 * the month, so a development site shows a member's saved card and takes a payment from it (docs/design.md
 * PAY-9, OPS-6). Each card is given by the development payment plugin through a checkout that charges
 * nothing, as a person's own would be, and saved through the payments part's own way of saving a method a
 * plugin gave. It runs only where the registry lists the development payment plugin, which it does on a
 * developer's machine alone, and only where no other payment plugin has a yes in a column of the payment
 * settings (PAY-4); it switches the development plugin on where it is off, and gives it a yes in every
 * column. A person who has a saved method is left as they are, so a load after the
 * first saves nothing. What it did is said in one line of the load's output.
 */
final class CardSamples implements SampleChapterOutside
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /** What the load's line says it did. */
    private string $did = 'cards: none saved, since the development payment plugin is not on this machine';

    /**
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Switches the development plugin on.
     * @param  PaymentMethods  $methods  Saves each card.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  ConnectionInterface  $database  The transaction that switches the plugin on.
     * @param  PaymentPluginUsesFixture  $uses  Gives the plugin a yes in every column of the payment settings.
     * @param  PaymentPluginUses  $matrix  Whether another payment plugin has a yes in a column.
     */
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly PluginAdministration $administration,
        private readonly PaymentMethods $methods,
        private readonly SettingsReader $settings,
        private readonly ConnectionInterface $database,
        private readonly PaymentPluginUsesFixture $uses,
        private readonly PaymentPluginUses $matrix,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'cards';
    }

    /**
     * What it holds, and what it did.
     */
    #[\Override]
    public function words(): string
    {
        return $this->did;
    }

    /**
     * Nothing at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing through the walk.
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
     * Nothing more as the load catches up: the cards are saved before it, outside any transaction.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Save a card for each paying sample member who has no saved method, at the real now, outside any
     * transaction, since the plugin keeps a checkout it began only once the transaction it began in has
     * ended.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function outside(SampleContext $context): int
    {
        $plugin = $this->plugin();
        if ($plugin === null) {
            return 0;
        }
        $handed = $this->registry->paymentPlugin($plugin);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->did = 'cards: none saved, since the development payment plugin could not be asked';

            return 0;
        }
        $made = 0;
        foreach ($this->payers($context) as $person) {
            if ($this->methods->savedFor($person) === null && $this->saveCard($handed, $plugin, $person)) {
                $made++;
            }
        }

        return $made;
    }

    /**
     * The development payment plugin, switched on where it is off, with a yes in every column of the
     * payment settings; null where it is not on this machine, or another payment plugin has a yes in a
     * column of the payment settings.
     */
    private function plugin(): ?InstalledPlugin
    {
        $found = null;
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                continue;
            }
            if ($plugin->manifest->name === self::PLUGIN) {
                $found = $plugin;
            } elseif ($this->matrix->storedUsesOf($plugin) !== []) {
                $this->did = 'cards: none saved, since the payment settings offer another payment plugin';

                return null;
            }
        }
        if ($found === null) {
            return null;
        }
        if ($found->state === PluginState::InUse) {
            $this->did = 'cards saved through the development payment plugin, on for payments on this machine';
            $this->uses->giveEveryYes($found);

            return $found;
        }
        $changed = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($found, PluginState::InUse));
        if (! $changed instanceof InstalledPlugin) {
            $this->did = 'cards: none saved, since the development payment plugin could not be switched on';

            return null;
        }
        $this->did = 'cards saved through the development payment plugin, which this load switched on for payments on this machine';
        $this->uses->giveEveryYes($changed);

        return $changed;
    }

    /**
     * The sample member and each sample member who pays by the month, in the set's order, but for the
     * members whose cases of a failed payment the admins follow, who pay without a saved card.
     *
     * @param  SampleContext  $context  The load.
     * @return list<Person>
     */
    private function payers(SampleContext $context): array
    {
        $payers = [];
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            $monthly = $sample->planKey !== null && (SampleSetWords::PLANS[$sample->planKey][2] ?? null) === 'monthly';
            $standing = in_array($sample->standing, [SamplePerson::GOOD, SamplePerson::GRACE], true) || ($sample->household !== null && $sample->standing === null);
            $withoutCard = isset(RecoverySamples::CASES[$sample->number]);
            if ($person !== null && ($sample->firstName === 'Ada' || ($sample->pays() && $monthly && $standing && ! $sample->suspended && ! $withoutCard))) {
                $payers[] = $person;
            }
        }

        return $payers;
    }

    /**
     * Save a card for a person through a checkout of the plugin that charges nothing.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  InstalledPlugin  $plugin  The plugin, as installed.
     * @param  Person  $person  Whose card it is.
     * @return bool Whether a card was saved.
     */
    private function saveCard(GuardedPaymentPlugin $handed, InstalledPlugin $plugin, Person $person): bool
    {
        $reference = 'sample-card-'.$person->public_id;
        $nothing = new Money(0, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        $start = $handed->beginCheckout(new PaymentCheckoutRequest($reference, 'key-'.$reference, $nothing, true, 'A saved card'));
        if (! $start instanceof PaymentCheckoutStart) {
            return false;
        }
        $outcome = $handed->completeCheckout(new PaymentCheckoutCompletion($reference, 'key-'.$reference, $nothing, true, 'A saved card', ['checkout' => $start->companyReference, 'testOutcome' => 'succeeded'], $start->companyReference));
        if (! $outcome instanceof PaymentCheckoutOutcome || $outcome->savedMethod === null) {
            return false;
        }

        return ! $this->methods->save($person, $plugin, $outcome->savedMethod) instanceof Refusal;
    }
}
