<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\TextConsents;

use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;

/**
 * Read a person's consent to texts (docs/design.md MSG-9, POR-9): the wording they are shown before they
 * agree, with the version agreeing names, whether they hold a consent and at which number, and whether
 * they may be texted now. A person reads their own; who else may is the permission function's.
 */
final readonly class ReadPersonTextConsent
{
    /**
     * @param  TextConsentRepository  $consents  The consents.
     */
    public function __construct(private TextConsentRepository $consents) {}

    /**
     * Read it.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): NotificationTextConsent
    {
        return NotificationTextConsent::read($personId, $this->consents);
    }
}
