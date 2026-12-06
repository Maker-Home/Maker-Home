<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Enums\Files\StoredFileType;
use App\Models\Documents\DocumentVersion;
use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * The PDF of a version of an agreement given as one (docs/design.md AGR-1, AGR-2, SEC-17): the one stored file a
 * version of format `pdf` holds, kept by the files part under the purpose {@see PURPOSE} with the version as its
 * owner, kept, read and given through {@see StoredFiles} alone. The version is kept as written, so the files part
 * never removes its file, and it stands as long as the version does: what was signed can always be read. It goes
 * only with a version nobody signed that is deleted by its own rule (AGR-1, {@see removeWithVersion()}).
 *
 * The PDF is sent in base64 inside the publish, and every request, JSON included, is held to
 * `requestSizeLimitBytes` (25 MiB by default, by the middleware that limits a request's size); the base64 of
 * {@see MAX_BYTES} bytes is {@see BASE64_MAX} characters, 6,666,668, well inside it. The file is not kept encrypted, since an agreement holds no person's data,
 * so its record keeps the SHA-256 of its plain bytes: the digest of exactly what was signed.
 */
final readonly class DocumentVersionPdfs
{
    /** The purpose a version's PDF is kept for. */
    public const string PURPOSE = 'documentVersionPdf';

    /**
     * The largest PDF a version takes: five million bytes. A request's body is held several times over while it
     * is checked, so the limit is set where a publish at the limit stays under half of a worker's memory.
     */
    public const int MAX_BYTES = 5_000_000;

    /**
     * The longest base64 of a PDF taken: of {@see MAX_BYTES} bytes, padded, 6,666,668 characters, four for each
     * three bytes begun. Whole division, written so a constant expression can hold it.
     */
    public const int BASE64_MAX = 4 * (self::MAX_BYTES + 2 - (self::MAX_BYTES + 2) % 3) / 3;

    /**
     * @param  StoredFiles  $files  Keeps, reads and gives the files.
     */
    public function __construct(
        private StoredFiles $files,
    ) {}

    /**
     * The purpose of a version's PDF, as the part declares it: a PDF alone, up to {@see MAX_BYTES}, not
     * encrypted, since what an agreement says is no person's.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, DocumentVersion::class, [StoredFileType::Pdf], self::MAX_BYTES, false);
    }

    /**
     * Keep a version's PDF, inside the transaction that writes the version.
     *
     * @param  DocumentVersion  $version  The version, of format `pdf`, saved in this transaction.
     * @param  \SplFileObject  $pdf  The PDF's bytes, read once from its start.
     * @return StoredFile|FileRefused|Refusal Refused for its type, its size or as empty; a refusal with code
     *                                        `unavailable` when no storage plugin can take it now.
     */
    public function keep(DocumentVersion $version, #[\SensitiveParameter] \SplFileObject $pdf): StoredFile|FileRefused|Refusal
    {
        return $this->files->keep(self::PURPOSE, $version, $pdf);
    }

    /**
     * Remove a version's PDF, inside the transaction that removes the version by its own rule (AGR-1); a version
     * of text holds none.
     *
     * @param  DocumentVersion  $version  The version, being removed ({@see DocumentVersion::removeUnderRule()}).
     * @return int How many were removed: one for a version given as a PDF, none for a text.
     */
    public function removeWithVersion(DocumentVersion $version): int
    {
        return $this->files->removeAllOf(self::PURPOSE, $version);
    }

    /**
     * The PDF each of some versions holds, read in one statement however many versions there are.
     *
     * @param  list<DocumentVersion>  $versions  The versions.
     * @return array<int, StoredFile> By the versions' row keys; a version that holds none is left out.
     */
    public function of(array $versions): array
    {
        $found = [];
        foreach ($this->files->ofOwners(self::PURPOSE, array_map(static fn (DocumentVersion $version): int => $version->id, $versions)) as $ownerId => $files) {
            $found[$ownerId] = $files[0];
        }

        return $found;
    }

    /**
     * A version's PDF as an answer: an attachment of type PDF that must not be stored, saved under the version's
     * title.
     *
     * @param  DocumentVersion  $version  The version.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a version that holds no PDF, or
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(DocumentVersion $version): StoredFileDownload|Refusal
    {
        $file = $this->of([$version])[$version->id] ?? null;
        if ($file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $version, $file->public_id, $version->title);
    }
}
