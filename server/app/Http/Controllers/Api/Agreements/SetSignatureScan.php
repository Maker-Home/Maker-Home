<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\Agreements\SetSignatureScanRequest;
use App\Http\Resources\Agreements\SignatureScan;
use App\Models\Agreements\AgreementSignature;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\SignatureScans;
use App\Support\Files\FileRefused;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * Attach the scan of an agreement signed on paper (docs/design.md AGR-2, AGR-7, SEC-17), called by an
 * admin's page of the person right after the paper signature is recorded. A signature on paper takes one
 * scan, once, and it is never replaced or removed; its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted.
 */
final readonly class SetSignatureScan
{
    /**
     * @param  SignatureScans  $scans  Keeps the scan.
     * @param  AgreementSignatures  $signatures  Names the person the signature is for.
     */
    public function __construct(
        private SignatureScans $scans,
        private AgreementSignatures $signatures,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetSignatureScanRequest  $request  The scan.
     * @param  AgreementSignature  $agreementSignatureId  The signature the path names.
     * @return SignatureScan|Refusal A refusal with code `fileRefused` for a scan of a type not taken, too
     *                               large or empty; `scanNotTaken` for a signature that has its scan
     *                               already or was not signed on paper; `requestTooLarge` for a body past
     *                               what one request may carry; `unavailable` when no file can be kept
     *                               now, or when fewer bytes arrived than the call stated.
     *
     * @throws \LogicException When the person the signature is for is not on file with a public id,
     *                         which a signature never allows.
     */
    public function __invoke(SetSignatureScanRequest $request, AgreementSignature $agreementSignatureId): SignatureScan|Refusal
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
        $personId = PublicId::fromText($this->signatures->peopleNamedBy([$agreementSignatureId])[$agreementSignatureId->person_id] ?? '');
        if ($personId instanceof Refusal) {
            throw new \LogicException('A signature\'s person is on file, with a public id.');
        }

        return SignatureScan::of($agreementSignatureId->publicId(), $personId, $kept);
    }
}
