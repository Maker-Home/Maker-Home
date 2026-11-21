<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\LedgerReader;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LineView;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of the member's Payments page, the checkout and the pay link stand on
 * (docs/codingStandards.md, Browser tests; docs/design.md POR-6, PAY-24): a member who signs in with a
 * password and owes one invoice, three days overdue, with the development payment plugin in use, and a
 * saved card where a spec asks one; and, for the pay link, a case of a failed payment opened for that
 * invoice with the path of its link, as the message would carry it. Each call makes a member of its own.
 * Everything is made through the parts' own services, never by writing rows. The caller sets who is acting.
 */
final readonly class MemberPaymentsScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /** What the invoice charges, in minor units. */
    private const int AMOUNT = 2500;

    /** The path of the frontend's page a pay link opens, and the name of its secret in the query. */
    private const string LINK_PATH = '/pay?link=';

    /**
     * @param  SignInPagesFixture  $signIns  A member who signs in with a password.
     * @param  MemberRegisterScreensFixture  $withCard  A member with a membership and a saved card.
     * @param  LedgerFixture  $ledger  The invoice.
     * @param  LedgerReader  $reader  The invoice's lines.
     * @param  RecoveryCases  $cases  The case of the failed payment.
     * @param  SinglePurposeLinkService  $links  The case's link.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  ConnectionInterface  $database  The transactions the invoice, the case and the link are made in.
     * @param  PaymentPluginUsesFixture  $uses  Gives the plugin a yes in every column of the payment settings.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private MemberRegisterScreensFixture $withCard,
        private LedgerFixture $ledger,
        private LedgerReader $reader,
        private RecoveryCases $cases,
        private SinglePurposeLinkService $links,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private ConnectionInterface $database,
        private PaymentPluginUsesFixture $uses,
    ) {}

    /**
     * A member who owes one invoice, three days overdue, with the development payment plugin in use.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @param  bool  $withCard  Whether a card is saved for them, with a membership in good standing.
     * @return array{person: Person, address: string, invoice: Invoice, plugin: bool}
     */
    public function member(string $password, bool $withCard = false): array
    {
        $plugin = $this->plugin() !== null;
        $made = $withCard ? $this->withCard->member($password) : $this->signIns->withPassword($password);
        $person = $made['person'];
        $invoice = $this->database->transaction(fn (): Invoice => $this->ledger->invoice($person, [self::AMOUNT], dueInDays: -3));

        return ['person' => $person, 'address' => $made['address'], 'invoice' => $invoice, 'plugin' => $plugin];
    }

    /**
     * A member who owes one invoice, with a case of a failed payment opened for it, as for a member with no
     * saved card, and the path of the case's link, its secret in the query, as the message carries it.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, invoice: Invoice, plugin: bool, payLink: string}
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
            $caseId = $this->cases->open(new RecoveryOpening(InvoiceLineType::Fee, $person->public_id, $person->public_id, $lineIds, RecoveryCause::NoSavedMethod));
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
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::PLUGIN) {
                continue;
            }
            $inUse = $plugin->state === PluginState::InUse ? $plugin : $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));
            if (! $inUse instanceof InstalledPlugin) {
                return null;
            }
            $this->uses->giveEveryYes($inUse);

            return $inUse;
        }

        return null;
    }
}
