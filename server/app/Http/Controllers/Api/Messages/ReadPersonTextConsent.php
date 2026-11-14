<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Resources\Messages\NotificationTextConsent;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentBook;

/**
 * Read a person's consent to texts (docs/design.md MSG-9, POR-9): the wording they are shown before they
 * agree, with the version agreeing names, whether they hold a consent and at which number, and whether
 * they may be texted now. A person reads their own; who else may is the permission function's.
 */
final readonly class ReadPersonTextConsent
{
    /**
     * @param  TextConsentBook  $consents  The consents.
     */
    public function __construct(private TextConsentBook $consents) {}

    /**
     * Read it.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): NotificationTextConsent
    {
        return NotificationTextConsent::of($personId->publicId(), $this->consents->wording(), $this->consents->wordingVersion(), $this->consents->standing($personId), $this->consents->numberFor($personId) !== null);
    }
}
