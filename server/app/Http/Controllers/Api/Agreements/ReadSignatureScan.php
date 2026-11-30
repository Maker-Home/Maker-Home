<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Models\Agreements\AgreementSignature;
use App\Services\Agreements\SignatureScans;
use App\Services\Audit\AuditPath;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read the scan of an agreement signed on paper, as the file (docs/design.md AGR-2, AGR-7, SEC-17, SEC-62,
 * AUD-2), called by a page that shows a person's agreements when its Scan is opened: an attachment that
 * nothing along the way may keep. It holds the legal name as signed, so it is given as the person's contact
 * details are (MEM-13): to the person, a guardian, and a role or key that reads the person's agreements and
 * views people; anyone else is refused exactly as a signature that does not exist is refused them (SEC-10),
 * and one with no scan is answered not found. Each reading is recorded on the signature as a sensitive read,
 * whoever reads it.
 */
final readonly class ReadSignatureScan
{
    /**
     * @param  SignatureScans  $scans  Gives the scan.
     * @param  AuditPath  $audit  Records the reading.
     */
    public function __construct(
        private SignatureScans $scans,
        private AuditPath $audit,
    ) {}

    /**
     * The scan.
     *
     * @param  AgreementSignature  $agreementSignatureId  The signature the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the signature has no scan;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(AgreementSignature $agreementSignatureId): StoredFileDownload|Refusal
    {
        $download = $this->scans->download($agreementSignatureId);
        if ($download instanceof StoredFileDownload) {
            $this->audit->recordSensitiveRead($agreementSignatureId);
        }

        return $download;
    }
}
