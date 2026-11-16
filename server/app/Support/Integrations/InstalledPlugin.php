<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\PluginAbility;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A plugin whose folder is in place (docs/design.md INT-2, INT-12, INT-15): its manifest, its id, the
 * state an admin gave it, and whether it fits the contracts this server has. A plugin that does not
 * fit is still listed, so an admin sees why it is refused, and the registry hands it to nobody. So is one
 * whose folder has changed since an admin last accepted it (SEC-25): giving it a state again accepts it.
 * So is one that may reach an outside system, on a developer's machine (OPS-6): it fits nowhere there,
 * unless its manifest gives it a dev mode (D278, D289).
 */
final readonly class InstalledPlugin
{
    /**
     * @param  PluginManifest  $manifest  Its manifest.
     * @param  PublicId  $id  Its id: its record's, or, before it has one, the one its record will get.
     * @param  PluginState  $state  Its state; off until an admin first changes it.
     * @param  ?int  $recordId  The row key of its record; null before it has one. Never leaves the server.
     * @param  ?string  $unfit  Why it does not fit, for an admin; null when it fits.
     * @param  string  $manifestHash  The SHA-256 of the manifest in its folder now, in hex.
     * @param  bool  $updateWaiting  Whether the only reason it does not fit is that its folder changed
     *                               since an admin accepted it.
     * @param  bool  $heldOnDevelopment  Whether it does not fit because it may reach an outside system and
     *                                   this is a developer's machine.
     * @param  ?bool  $devModeValue  The value where the site decides its dev mode setting, whatever is
     *                               stored: true on a development site, which runs it in its dev mode,
     *                               false on a production site, which never does; null where an admin
     *                               decides it as any other setting, in a test run, and for a plugin
     *                               with no such setting.
     * @param  bool  $readsOnlyInDevMode  Whether this development site uses it in a dev mode that is reading
     *                                    alone, as it is (D289).
     * @param  ?string  $devModeCredentials  The manifest's words on which credentials to give it, where this
     *                                       development site uses it by them (D290, D292); null elsewhere.
     */
    public function __construct(
        public PluginManifest $manifest,
        public PublicId $id,
        public PluginState $state,
        public ?int $recordId,
        public ?string $unfit,
        public string $manifestHash = '',
        public bool $updateWaiting = false,
        public bool $heldOnDevelopment = false,
        public ?bool $devModeValue = null,
        public bool $readsOnlyInDevMode = false,
        public ?string $devModeCredentials = null,
    ) {}

    /**
     * Its name.
     */
    public function name(): string
    {
        return $this->manifest->name;
    }

    /**
     * Whether this site runs it in its dev mode: reaching only its company's test account (D278), reading
     * alone (D289), or by the credentials its manifest says to give it (D292).
     */
    public function devMode(): bool
    {
        return $this->devModeValue === true || $this->readsOnlyInDevMode || $this->devModeCredentials !== null;
    }

    /**
     * Whether it fits the contracts it names (INT-12).
     *
     * @return true|Refusal A refusal with code `interfaceVersionMismatch` that says why not, or
     *                      `realSystemInDevelopment` for one held back on a developer's machine.
     */
    public function fits(): true|Refusal
    {
        if ($this->unfit === null) {
            return true;
        }
        if ($this->heldOnDevelopment) {
            return new Refusal(
                RefusalCode::RealSystemInDevelopment,
                "No dev mode available: the plugin {$this->manifest->name} is not used on this development site.",
                $this->unfit,
            );
        }

        return new Refusal(
            RefusalCode::InterfaceVersionMismatch,
            $this->updateWaiting
                ? "The plugin {$this->manifest->name} was updated, and is not used until an admin approves the update by changing its state."
                : "The plugin {$this->manifest->name} was built for another version of this server, and cannot be used until it is updated.",
            $this->unfit,
        );
    }

    /**
     * Whether its manifest says it receives calls from its outside system (INT-9).
     */
    public function receivesCalls(): bool
    {
        return $this->manifest->webhookContractVersion !== null;
    }

    /**
     * Whether it has an address for incoming calls now: it receives calls, it fits, and it is not off.
     */
    public function hasAddress(): bool
    {
        return $this->receivesCalls() && $this->unfit === null && $this->state->isHanded();
    }

    /**
     * Whether it declares an optional ability (INT-4).
     *
     * @param  PluginAbility  $ability  The ability.
     */
    public function can(PluginAbility $ability): bool
    {
        return $this->manifest->declares($ability);
    }

    /**
     * The same plugin in another state, with its record.
     *
     * @param  PluginState  $state  The state.
     * @param  int  $recordId  Its record's row key.
     * @param  bool  $accepted  Whether an admin has just accepted its folder as it is now.
     */
    public function withRecord(PluginState $state, int $recordId, bool $accepted = false): self
    {
        $waiting = $this->updateWaiting && ! $accepted;

        return new self($this->manifest, $this->id, $state, $recordId, $this->updateWaiting && ! $waiting ? null : $this->unfit, $this->manifestHash, $waiting, $this->heldOnDevelopment, $this->devModeValue, $this->readsOnlyInDevMode, $this->devModeCredentials);
    }
}
