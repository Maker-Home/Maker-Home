<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A note an admin wrote of a dispute, as the API gives it (PAY-11): what they wrote, when, and the admin or the
 * integration key that wrote it. It is what admins record about the payer's money for their own work, so it is given
 * only to a caller shown both the payer's money and their admin class (SEC-10).
 */
#[Example(['id' => 'Bs5kD8tL', 'words' => 'Sent the signed agreement and the door log to the payment company.', 'writtenAt' => '2030-05-04T18:30:00Z', 'writtenByPersonId' => 'Vc9hM4pQ'])]
final readonly class PaymentReportsDisputeNote implements PersonRecordResource
{
    /**
     * @param  PublicId  $payerId  The dispute's payer, whom the note is about; not a field.
     * @param  PublicId  $id  The note's id.
     * @param  string  $words  The note.
     * @param  \DateTimeInterface  $writtenAt  When it was written.
     * @param  ?PublicId  $writtenByPersonId  The admin who wrote it; null where an integration key did.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     */
    public function __construct(
        private PublicId $payerId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public string $words,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public \DateTimeInterface $writtenAt,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public ?PublicId $writtenByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
    ) {}

    /**
     * The payer the note is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payerId;
    }
}
