<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\PaymentPluginUses;
use App\Services\Settings\SettingsStore;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LineView;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of the member's Payments page, the checkout and the pay link stand on
 * (docs/codingStandards.md, Browser tests; docs/design.md POR-6, PAY-24): a member who signs in with a
 * password and owes one invoice, three days overdue, with the development payment plugin in use, and a
 * saved card where a spec asks one, and the second development payment plugin offered after it to customers
 * where a spec asks two ways to pay (PAY-4); and, for the pay link, a case of a failed payment opened for that
 * invoice with the path of its link, as the message would carry it. Each call makes a member of its own.
 * Everything is made through the parts' own services, never by writing rows. The caller sets who is acting.
 */
final readonly class MemberPaymentsScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = PaymentPluginUsesFixture::DEVELOPMENT_PLUGIN;

    /** The second development payment plugin, by its manifest's name: a copy of the first under its own. */
    private const string SECOND_PLUGIN = 'SamplePaymentsTwo';

    /** What the invoice charges, in minor units. */
    private const int AMOUNT = 2500;

    /** The path of the frontend's page a pay link opens, and the name of its secret in the query. */
    private const string LINK_PATH = '/pay?link=';

    /**
     * @param  SignInPagesFixture  $signIns  A member who signs in with a password.
     * @param  MemberRegisterScreensFixture  $withCard  A member with a membership and a saved card.
     * @param  LedgerFixture  $ledger  The invoice.
     * @param  LedgerReader  $reader  The invoice's lines.
     * @param  RecoveryCaseRepository  $cases  The case of the failed payment.
     * @param  SinglePurposeLinkService  $links  The case's link.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  ConnectionInterface  $database  The transactions the invoice, the case and the link are made in.
     * @param  PaymentPluginUsesFixture  $uses  Gives the plugin a yes in every column of the payment settings.
     * @param  SettingsStore  $settings  Writes the payment settings' matrix for the second plugin.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private MemberRegisterScreensFixture $withCard,
        private LedgerFixture $ledger,
        private LedgerReader $reader,
        private RecoveryCaseRepository $cases,
        private SinglePurposeLinkService $links,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private ConnectionInterface $database,
        private PaymentPluginUsesFixture $uses,
        private SettingsStore $settings,
    ) {}

    /**
     * A member who owes one invoice, three days overdue, with the development payment plugin in use. With a
     * second plugin, the second development payment plugin is put on too and offered in both customers'
     * columns of the payment settings after the first, and not in the admin's. Without, where it is on, it is
     * taken out of every column and left on, so the customer is offered one way to pay.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @param  bool  $withCard  Whether a card is saved for them, with a membership in good standing.
     * @param  bool  $secondPlugin  Whether the customer is offered a second way to pay.
     * @return array{person: Person, address: string, invoice: Invoice, plugin: bool, secondPlugin: bool}
     */
    public function member(string $password, bool $withCard = false, bool $secondPlugin = false): array
    {
        $first = $this->plugin();
        $plugin = $first !== null;
        $second = $this->second($first, $secondPlugin);
        $made = $withCard ? $this->withCard->member($password) : $this->signIns->withPassword($password);
        $person = $made['person'];
        $invoice = $this->database->transaction(fn (): Invoice => $this->ledger->invoice($person, [self::AMOUNT], dueInDays: -3));

        return ['person' => $person, 'address' => $made['address'], 'invoice' => $invoice, 'plugin' => $plugin, 'secondPlugin' => $second];
    }

    /**
     * A member who owes one invoice, with a case of a failed payment opened for it, as for a member with no
     * saved card, and the path of the case's link, its secret in the query, as the message carries it.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, invoice: Invoice, plugin: bool, secondPlugin: bool, payLink: string}
     *
     * @throws \LogicException When the case or its link is refused.
     */
    public function payLink(string $password): array
    {
        $made = $this->member($password);
        $person = $made['person'];
        $invoice = $made['invoice'];
        $secret = $this->database->transaction(function () use ($person, $invoice): string {
            $lineIds = array_map(static fn (LineView $line): string => $line->line->public_id, $this->reader->view($invoice)->lines);
            $caseId = $this->cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::Fee, $person->public_id, $person->public_id, $lineIds, RecoveryCause::NoSavedMethod));
            if ($caseId instanceof Refusal) {
                throw new \LogicException("The sample case was refused: {$caseId->devMessage}");
            }
            $secret = $this->links->issue(SinglePurposeLinkType::PayOverdue, $caseId);
            if ($secret instanceof Refusal) {
                throw new \LogicException("The sample case's link was refused: {$secret->devMessage}");
            }

            return $secret;
        });

        return [...$made, 'payLink' => self::LINK_PATH.rawurlencode($secret)];
    }

    /**
     * The development payment plugin, in use: put in use where it is not, with a yes in every column of the
     * payment settings; null where it is not on this machine.
     */
    private function plugin(): ?InstalledPlugin
    {
        $inUse = $this->inUse(self::PLUGIN);
        if ($inUse !== null) {
            $this->uses->giveEveryYes($inUse);
        }

        return $inUse;
    }

    /**
     * The second development payment plugin, offered after the first in both customers' columns, put on where
     * it is asked; where it is not asked and is on, taken out of every column. Whether it is offered now.
     *
     * @param  ?InstalledPlugin  $first  The first development payment plugin, in use; null where it is not on this machine.
     * @param  bool  $asked  Whether a second way to pay is asked.
     *
     * @throws \LogicException When the matrix is not declared, or its check refuses the change.
     */
    private function second(?InstalledPlugin $first, bool $asked): bool
    {
        if ($first === null) {
            return false;
        }
        $second = $asked ? $this->inUse(self::SECOND_PLUGIN) : $this->installed(self::SECOND_PLUGIN);
        if ($second === null || $second->state !== PluginState::InUse) {
            return false;
        }
        $declaration = $this->settings->declared(PaymentsSettings::PLUGIN_USES) ?? throw new \LogicException('The payment settings\' matrix is not declared.');
        $set = $this->database->transaction(function () use ($declaration, $first, $second, $asked): SettingView|Refusal|null {
            $stored = (array) $this->settings->storedValue($declaration);
            $value = [];
            foreach (PaymentPluginUse::cases() as $use) {
                $ids = is_array($stored[$use->value] ?? null) ? array_values(array_filter($stored[$use->value], fn (mixed $id): bool => is_string($id) && $id !== $second->id->value && $this->canTake($id, $use))) : [];
                if ($asked && $use->isCustomers()) {
                    $at = array_search($first->id->value, $ids, true);
                    array_splice($ids, $at === false ? count($ids) : $at + 1, 0, [$second->id->value]);
                }
                $value[$use->value] = $ids;
            }
            $now = [];
            foreach (PaymentPluginUse::cases() as $use) {
                $now[$use->value] = is_array($stored[$use->value] ?? null) ? array_values($stored[$use->value]) : [];
            }

            return $value === $now ? null : $this->settings->set($declaration, $value);
        });
        if ($set instanceof Refusal) {
            throw new \LogicException("The payment settings refused the offer of {$second->name()}: {$set->devMessage}");
        }

        return $asked;
    }

    /**
     * A development payment plugin, in use: put in use where it is not; null where it is not on this machine
     * or cannot be put in use.
     *
     * @param  string  $name  Its manifest's name.
     */
    private function inUse(string $name): ?InstalledPlugin
    {
        $plugin = $this->installed($name);
        if ($plugin === null || $plugin->state === PluginState::InUse) {
            return $plugin;
        }
        $changed = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));

        return $changed instanceof InstalledPlugin ? $changed : null;
    }

    /**
     * A payment plugin on this machine, by its manifest's name, on or off; null where it is not here.
     *
     * @param  string  $name  Its manifest's name.
     */
    private function installed(string $name): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability === Capability::PaymentInterface && $plugin->manifest->name === $name) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * Whether the plugin an id names can still take a yes for a use, as the matrix's check asks.
     *
     * @param  string  $id  The plugin's id, as the matrix holds it.
     * @param  PaymentPluginUse  $use  The use.
     */
    private function canTake(string $id, PaymentPluginUse $use): bool
    {
        $plugin = $this->registry->find($id);

        return $plugin !== null && $plugin->manifest->capability === Capability::PaymentInterface && PaymentPluginUses::refusalOf($plugin, $use) === null;
    }
}
