<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Agreements\AgreementSigner;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A document that must be signed that a session asks and a person registered for it is not current in now, as
 * the roster and the check-in give it (AGR-6, AGR-8, CNT-7): an agreement its place requires or a document its
 * program asks, by its id and the title of the version it stands at, the parts it takes for the person and who
 * of them still signs. The person is checked in once nothing is left.
 */
#[Example(['documentId' => 'Jx4pS9mC', 'title' => 'Shop safety agreement', 'stillToSign' => ['person'], 'signers' => ['person']])]
final readonly class CheckInToSign
{
    /**
     * @param  PublicId  $documentId  The document that must be signed.
     * @param  string  $title  The title of the version it stands at.
     * @param  list<AgreementSigner>  $stillToSign  Who still signs it now: `person`, the person themselves, and for a person under 18 `guardian`, a parent or guardian, each until their part counts; never empty.
     * @param  list<AgreementSigner>  $signers  The parts it takes for the person now: `person` alone for an adult, and `person` then `guardian` for a person under 18; `stillToSign` is always among them.
     */
    public function __construct(
        public PublicId $documentId,
        public string $title,
        public array $stillToSign,
        public array $signers,
    ) {}
}
