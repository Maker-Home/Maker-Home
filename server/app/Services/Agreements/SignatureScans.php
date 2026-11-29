<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Models\Agreements\AgreementSignature;
use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The scan of a signature on paper (docs/design.md AGR-2, AGR-7, SEC-17): a PDF, a JPEG or a PNG, kept
 * encrypted through the stored files under the purpose {@see PURPOSE}, whose files belong to the
 * signature. A signature on paper takes one scan, once: the scan is the evidence of what was signed, so it
 * is never replaced and never removed, as the signature is not, and it stays when the person's other
 * details are deleted (D147). A signature given any other way takes none.
 *
 * The scan is part of the signature, which is given to whoever sees the person's name, so its purpose
 * declares the class `name`; the operation that reads it asks its own permission first.
 */
final readonly class SignatureScans
{
    /** The purpose of the stored files a scan is kept under. */
    public const string PURPOSE = 'agreementSignatureScan';

    /** The largest scan taken, in bytes. */
    public const int MAX_BYTES = 20_000_000;

    /**
     * @param  StoredFiles  $files  Keeps and gives the scan.
     * @param  ConnectionResolverInterface  $connections  The transaction a scan is kept in. Its default connection is asked at each call.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The purpose a scan is kept under, which the part declares once. A scan shows the legal name as
     * written on paper (MEM-13), so it is given to a caller who sees the person's profile.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, AgreementSignature::class, [StoredFileType::Pdf, StoredFileType::Jpeg, StoredFileType::Png], self::MAX_BYTES, true, VisibilityClass::Profile);
    }

    /**
     * The largest scan taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Keep a signature's scan, under a lock on the signature, so that of two sent at once one is kept
     * and the other finds it there.
     *
     * @param  AgreementSignature  $signature  The signature.
     * @param  \SplFileObject  $scan  The scan, read once from its start.
     * @return StoredFile|FileRefused|Refusal Refused for its type, its size or as empty; a refusal with
     *                                        code `scanNotTaken` for a signature that has its scan already
     *                                        or was not signed on paper; `unavailable` when no file can be
     *                                        kept now.
     */
    public function set(AgreementSignature $signature, \SplFileObject $scan): StoredFile|FileRefused|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($signature, $scan): StoredFile|FileRefused|Refusal {
            $locked = AgreementSignature::query()->whereKey($signature->id)->lockForUpdate()->first();
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            if ($locked->place !== AgreementSigningPlace::Paper) {
                return new Refusal(RefusalCode::ScanNotTaken, 'Only an agreement signed on paper has a scan.', 'The signature was not signed on paper, so it takes no scan.');
            }
            if ($this->fileOf($locked) !== null) {
                return new Refusal(RefusalCode::ScanNotTaken, 'This signature has its scan already. A scan is never replaced.', 'The signature has its scan already; a scan is set once.');
            }

            return $this->files->keep(self::PURPOSE, $locked, $scan);
        });
    }

    /**
     * A signature's scan, if it has one.
     *
     * @param  AgreementSignature  $signature  The signature.
     */
    public function fileOf(AgreementSignature $signature): ?StoredFile
    {
        return $this->files->of(self::PURPOSE, $signature)[0] ?? null;
    }

    /**
     * Which of some signatures have their scan kept, in one statement whatever their number.
     *
     * @param  list<AgreementSignature>  $signatures  The signatures.
     * @return array<int, true> The row key of each one that has its scan.
     */
    public function scanned(array $signatures): array
    {
        if ($signatures === []) {
            return [];
        }
        $held = [];
        foreach (StoredFile::query()->where('purpose', self::PURPOSE)->whereIn('owner_id', array_map(static fn (AgreementSignature $signature): int => $signature->id, $signatures))->distinct()->pluck('owner_id') as $ownerId) {
            $held[(int) $ownerId] = true;
        }

        return $held;
    }

    /**
     * A signature's scan as an answer: an attachment that must not be stored, naming the person the
     * signature is for and the class its purpose declares.
     *
     * @param  AgreementSignature  $signature  The signature.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where it has no scan;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(AgreementSignature $signature): StoredFileDownload|Refusal
    {
        $file = $this->fileOf($signature);
        if ($file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $signature, $file->public_id, 'signedAgreement');
    }
}
