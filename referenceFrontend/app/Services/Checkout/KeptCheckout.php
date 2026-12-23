<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutsPresentation;

/**
 * A checkout this browser's session started, as the frontend keeps it.
 *
 * Its secret is its credential, and the browser never holds it. How it is shown is kept because the API
 * gives it only when the checkout starts and when it is tried again.
 */
final readonly class KeptCheckout
{
    /**
     * @param  string  $secret  Its secret, given once when it started.
     * @param  ?CheckoutsPresentation  $presentation  How it is shown; null where the API gave none.
     * @param  ?string  $returnState  The value that names it on the way back from a payment company's own
     *                                page; null for a checkout of fields.
     * @param  string  $backTo  The path on the frontend the person goes back to once it is done.
     * @param  string  $backLabel  What the link back says.
     * @param  ?string  $linkRecordId  The record of the pay link it was started from, whose token is
     *                                 dropped once it is paid; null where no link started it.
     */
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public ?CheckoutsPresentation $presentation,
        public ?string $returnState,
        public string $backTo,
        public string $backLabel,
        public ?string $linkRecordId = null,
    ) {}

    /** The same checkout shown another way, as a retry answers it. */
    public function shownAs(?CheckoutsPresentation $presentation): self
    {
        return new self($this->id, $this->secret, $presentation, $this->returnState, $this->backTo, $this->backLabel, $this->linkRecordId);
    }

    /**
     * It as the session keeps it.
     *
     * @return array{id: string, secret: string, presentation: ?array<string, mixed>, returnState: ?string, backTo: string, backLabel: string, linkRecordId: ?string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'secret' => $this->secret,
            'presentation' => $this->presentation?->toArray(),
            'returnState' => $this->returnState,
            'backTo' => $this->backTo,
            'backLabel' => $this->backLabel,
            'linkRecordId' => $this->linkRecordId,
        ];
    }

    /**
     * It from what the session keeps.
     *
     * @param  array<mixed>  $kept
     * @return ?self Null when what was kept is not of its form.
     */
    public static function fromArray(array $kept): ?self
    {
        $id = $kept['id'] ?? null;
        $secret = $kept['secret'] ?? null;
        $backTo = $kept['backTo'] ?? null;
        $backLabel = $kept['backLabel'] ?? null;
        $presentation = $kept['presentation'] ?? null;
        $returnState = $kept['returnState'] ?? null;
        $linkRecordId = $kept['linkRecordId'] ?? null;
        if (! is_string($id) || ! is_string($secret) || ! is_string($backTo) || ! is_string($backLabel) || $id === '' || $secret === ''
            || ! ($presentation === null || is_array($presentation)) || ! ($returnState === null || is_string($returnState)) || ! ($linkRecordId === null || is_string($linkRecordId))) {
            return null;
        }
        try {
            $shown = $presentation === null ? null : CheckoutsPresentation::fromArray($presentation);
        } catch (\Throwable) {
            return null;
        }

        return new self($id, $secret, $shown, $returnState, $backTo, $backLabel, $linkRecordId);
    }
}
