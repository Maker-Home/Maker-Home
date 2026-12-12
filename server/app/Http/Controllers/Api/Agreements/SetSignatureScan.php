<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\Agreements\SetSignatureScanRequest;
use App\Http\Resources\Agreements\AgreementSignature as SignatureResource;
use App\Models\Agreements\AgreementSignature;
use App\Services\Agreements\PersonAgreementsInclude;
use App\Services\Agreements\SignatureScans;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Attach the scan of an agreement signed on paper (docs/design.md AGR-2, AGR-7, SEC-17), called by an
 * admin's page of the person right after the paper signature is recorded. A signature on paper takes one
 * scan, once, and it is never replaced or removed; its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted. The signature is answered as the list of its person's agreements now gives it,
 * with its new tag (API-26).
 */
final readonly class SetSignatureScan
{
    /**
     * @param  SignatureScans  $scans  Keeps the scan.
     * @param  PersonAgreementsInclude  $agreements  The signature as the list of its person's agreements gives it.
     */
    public function __construct(
        private SignatureScans $scans,
        private PersonAgreementsInclude $agreements,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetSignatureScanRequest  $request  The scan.
     * @param  AgreementSignature  $agreementSignatureId  The signature the path names.
     * @return SignatureResource|Refusal The signature, its scan kept; a refusal with code `fileRefused` for a scan of a type not taken, too
     *                                   large or empty; `scanNotTaken` for a signature that has its scan
     *                                   already or was not signed on paper; `requestTooLarge` for a body past
     *                                   what one request may carry; `unavailable` when no file can be kept
     *                                   now, or when fewer bytes arrived than the call stated.
     *
     * @throws \LogicException When the signature is not on its person's list of agreements, which a signature
     *                         never allows.
     */
    public function __invoke(SetSignatureScanRequest $request, AgreementSignature $agreementSignatureId): SignatureResource|Refusal
    {
        $sent = $request->sentFile($this->scans->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->scans->set($agreementSignatureId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }
        if ($kept instanceof Refusal) {
            return $kept;
        }
        $answer = $this->agreements->signature($agreementSignatureId);
        if ($answer === null) {
            throw new \LogicException('A signature is on its person\'s list of agreements.');
        }

        return $answer;
    }
}
