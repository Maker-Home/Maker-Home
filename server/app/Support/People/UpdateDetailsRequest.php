<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\StatedAge;

/**
 * A change to the details a person keeps up to date themselves (docs/design.md MEM-13): only the
 * details marked as sent are changed, and a detail sent as null is removed. The two names are changed
 * here too, where sent; the date of birth is not: it is corrected under a role (MEM-1, AGE-1). The age
 * saved where no date of birth is known is changed here, where sent, by a caller who may correct the
 * record, as the operation asks (AGR-8, MEM-22). The person's switch of their Gravatar is changed here, where sent.
 */
final readonly class UpdateDetailsRequest
{
    /**
     * @param  bool  $changesEmail  Whether the address messages go to is sent.
     * @param  ?string  $email  The new address; null removes it.
     * @param  bool  $changesPhone  Whether the phone number is sent.
     * @param  ?string  $phone  The new number; null removes it.
     * @param  bool  $changesPostalAddress  Whether the postal address is sent.
     * @param  ?PostalAddress  $postalAddress  The new address; null removes it.
     * @param  bool  $changesEmergencyContact  Whether the emergency contact is sent.
     * @param  ?EmergencyContact  $emergencyContact  The new contact; null removes it.
     * @param  bool  $emailConfirmed  Whether a new address counts as confirmed, as one an import brought
     *                                does; one typed here is confirmed by a link sent to it.
     * @param  ?string  $displayName  The new display name; null leaves it as it is.
     * @param  ?string  $legalName  The new legal name; null leaves it as it is. The display name follows
     *                              it while the two were the same, unless a display name is sent too.
     * @param  bool  $changesStatedAge  Whether the age saved where no date of birth is known is sent.
     * @param  ?StatedAge  $statedAge  The age saved; null removes it.
     * @param  ?bool  $useGravatar  The person's switch of their Gravatar; null leaves it as it is.
     */
    public function __construct(
        public bool $changesEmail = false,
        public ?string $email = null,
        public bool $changesPhone = false,
        public ?string $phone = null,
        public bool $changesPostalAddress = false,
        public ?PostalAddress $postalAddress = null,
        public bool $changesEmergencyContact = false,
        public ?EmergencyContact $emergencyContact = null,
        public bool $emailConfirmed = false,
        public ?string $displayName = null,
        public ?string $legalName = null,
        public bool $changesStatedAge = false,
        public ?StatedAge $statedAge = null,
        public ?bool $useGravatar = null,
    ) {}
}
