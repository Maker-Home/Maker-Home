<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\CheckoutsPresentation;

/**
 * A checkout this browser's session started, as the frontend keeps it (decisions 23 and 58 of the phase 2
 * plan): its id, its secret, which is its credential and which the browser never holds, how it is shown,
 * which the API gives only when it starts and when it is tried again, the value that names it on the way
 * back from a payment company's own page, and where the person goes once it is done.
 */
final readonly class KeptCheckout
{
    /**
     * @param  string  $id  The checkout's id.
     * @param  string  $secret  Its secret, given once when it started.
     * @param  ?CheckoutsPresentation  $presentation  How it is shown; null where the API gave none.
     * @param  ?string  $returnState  The value that names it on the way back from a payment company's own
     *                                page; null for a checkout of fields.
     * @param  string  $backTo  The path on the frontend the person goes back to once it is done.
     * @param  string  $backLabel  What the link back says.
     * @param  ?string  $linkRecordId  The record of the link it was started from, whose token is
     *                                 dropped once it is paid or saved; null where no link started it.
     * @param  ?string  $linkType  The type of that link, which its token is kept under; null where no link
     *                             started it, or for a pay link's checkout kept before types were named.
     */
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
        public ?CheckoutsPresentation $presentation,
        public ?string $returnState,
        public string $backTo,
        public string $backLabel,
        public ?string $linkRecordId = null,
        public ?string $linkType = null,
    ) {}

    /**
     * The same checkout shown another way, as a retry answers it.
     *
     * @param  ?CheckoutsPresentation  $presentation  How it is shown now.
     */
    public function shownAs(?CheckoutsPresentation $presentation): self
    {
        return new self($this->id, $this->secret, $presentation, $this->returnState, $this->backTo, $this->backLabel, $this->linkRecordId, $this->linkType);
    }

    /**
     * It as the session keeps it.
     *
     * @return array{id: string, secret: string, presentation: ?array<string, mixed>, returnState: ?string, backTo: string, backLabel: string, linkRecordId: ?string, linkType: ?string}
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
            'linkType' => $this->linkType,
        ];
    }

    /**
     * It from what the session keeps.
     *
     * @param  array<mixed>  $kept  What was kept.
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
        $linkType = $kept['linkType'] ?? null;
        if (! is_string($id) || ! is_string($secret) || ! is_string($backTo) || ! is_string($backLabel) || $id === '' || $secret === ''
            || ! ($presentation === null || is_array($presentation)) || ! ($returnState === null || is_string($returnState)) || ! ($linkRecordId === null || is_string($linkRecordId)) || ! ($linkType === null || is_string($linkType))) {
            return null;
        }
        try {
            $shown = $presentation === null ? null : CheckoutsPresentation::fromArray($presentation);
        } catch (\Throwable) {
            return null;
        }

        return new self($id, $secret, $shown, $returnState, $backTo, $backLabel, $linkRecordId, $linkType);
    }
}
