<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Recovery\RecoveryMethodRequestReason;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Recovery\MethodRequests;
use App\Services\SignIn\SinglePurposeLinkService;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * What the browser specs of the link that saves a card stand on (docs/codingStandards.md, Browser tests;
 * docs/design.md PAY-49, SEC-32): a member who signs in with a password and holds no saved card, asked to
 * save one because their card could not be taken over, with the development payment plugin in use, and the
 * path of the request's link, its secret in the query, as the message would carry it. Each call makes a
 * member of its own. Everything is made through the parts' own services, never by writing rows. The caller
 * sets who is acting.
 */
final readonly class SaveLinkScreensFixture
{
    /** The development payment plugin, by its manifest's name. */
    private const string PLUGIN = 'SamplePayments';

    /** The path of the frontend's page a link that saves a card opens, and the name of its secret in the query. */
    private const string LINK_PATH = '/saveCard?link=';

    /**
     * @param  SignInPagesFixture  $signIns  A member who signs in with a password.
     * @param  MethodRequests  $requests  The request to save a card.
     * @param  SinglePurposeLinkService  $links  The request's link.
     * @param  PluginRegistry  $registry  The plugins on this machine.
     * @param  PluginAdministration  $administration  Puts the development payment plugin in use.
     * @param  ConnectionInterface  $database  The transactions the request and the link are made in.
     */
    public function __construct(
        private SignInPagesFixture $signIns,
        private MethodRequests $requests,
        private SinglePurposeLinkService $links,
        private PluginRegistry $registry,
        private PluginAdministration $administration,
        private ConnectionInterface $database,
    ) {}

    /**
     * A member asked to save a card, who holds none, with the path of the request's link.
     *
     * @param  string  $password  Their password, long enough for any account.
     * @return array{person: Person, address: string, requestId: string, plugin: bool, saveLink: string}
     *
     * @throws \LogicException When the request's link is refused.
     */
    public function saveLink(string $password): array
    {
        $plugin = $this->plugin() !== null;
        $made = $this->signIns->withPassword($password);
        $person = $made['person'];
        $request = $this->database->transaction(fn (): MethodRequest => $this->requests->start([$person], RecoveryMethodRequestReason::CardNotTakenOver, null)[0]);
        $secret = $this->links->issue(SinglePurposeLinkType::SaveMethod, $request->public_id);
        if ($secret instanceof Refusal) {
            throw new \LogicException("The sample request's link was refused: {$secret->devMessage}");
        }

        return [...$made, 'requestId' => $request->public_id, 'plugin' => $plugin, 'saveLink' => self::LINK_PATH.rawurlencode($secret)];
    }

    /**
     * The development payment plugin, in use: put in use where it is not; null where it is not on this
     * machine.
     */
    private function plugin(): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name !== self::PLUGIN) {
                continue;
            }
            if ($plugin->state === PluginState::InUse) {
                return $plugin;
            }
            $changed = $this->database->transaction(fn (): InstalledPlugin|Refusal => $this->administration->changeState($plugin, PluginState::InUse));

            return $changed instanceof InstalledPlugin ? $changed : null;
        }

        return null;
    }
}
