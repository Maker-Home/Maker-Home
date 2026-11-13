<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\ProviderAbility;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * A provider whose folder is in place (docs/design.md INT-2, INT-12, INT-15): its manifest, its id, the
 * state an admin gave it, and whether it fits the contracts this server has. A provider that does not
 * fit is still listed, so an admin sees why it is refused, and the registry hands it to nobody.
 */
final readonly class InstalledProvider
{
    /**
     * @param  ProviderManifest  $manifest  Its manifest.
     * @param  PublicId  $id  Its id: its record's, or, before it has one, the one its record will get.
     * @param  ProviderState  $state  Its state; off until an admin first changes it.
     * @param  ?int  $recordId  The row key of its record; null before it has one. Never leaves the server.
     * @param  ?string  $unfit  Why it does not fit the contracts, for an admin; null when it fits.
     */
    public function __construct(
        public ProviderManifest $manifest,
        public PublicId $id,
        public ProviderState $state,
        public ?int $recordId,
        public ?string $unfit,
    ) {}

    /**
     * Its name.
     */
    public function name(): string
    {
        return $this->manifest->name;
    }

    /**
     * Whether it fits the contracts it names (INT-12).
     *
     * @return true|Refusal A refusal with code `interfaceVersionMismatch` that says why not.
     */
    public function fits(): true|Refusal
    {
        if ($this->unfit === null) {
            return true;
        }

        return new Refusal(
            RefusalCode::InterfaceVersionMismatch,
            "The provider {$this->manifest->name} was built for another version of its interface, and cannot be used until it is updated.",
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
     * @param  ProviderAbility  $ability  The ability.
     */
    public function can(ProviderAbility $ability): bool
    {
        return $this->manifest->declares($ability);
    }

    /**
     * The same provider in another state, with its record.
     *
     * @param  ProviderState  $state  The state.
     * @param  int  $recordId  Its record's row key.
     */
    public function withRecord(ProviderState $state, int $recordId): self
    {
        return new self($this->manifest, $this->id, $state, $recordId, $this->unfit);
    }
}
