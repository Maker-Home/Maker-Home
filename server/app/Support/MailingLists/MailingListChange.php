<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

/**
 * What changes of a mailing list (docs/design.md MSG-3, MIG-25): its name, what it is for, whether the
 * public may ask to join it, its retirement, and its being taken into this system's charge. A part left
 * null, or false, is left as it is.
 */
final readonly class MailingListChange
{
    /**
     * @param  ?string  $name  Its new name; null to leave it.
     * @param  ?string  $description  What it is for now; null to leave it.
     * @param  ?bool  $openToPublic  Whether the public may ask to join it now; null to leave it.
     * @param  bool  $retire  Whether it is retired now.
     * @param  bool  $takeIntoCharge  Whether this system takes it into its charge now, once and for good.
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public ?bool $openToPublic = null,
        public bool $retire = false,
        public bool $takeIntoCharge = false,
    ) {}

    /**
     * Whether it changes anything but who is in charge.
     */
    public function changesTheList(): bool
    {
        return $this->name !== null || $this->description !== null || $this->openToPublic !== null || $this->retire;
    }
}
