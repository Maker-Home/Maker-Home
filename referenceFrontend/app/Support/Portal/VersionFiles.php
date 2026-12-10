<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\DocumentVersionFile;
use App\Http\Controllers\Public\Documents\ShowVersionFile;
use Closure;

/**
 * The files a version of a document held, as <x-feature::documents.version-body> draws them where the version's text names them
 * (docs/design.md CNT-4, CNT-7): by their ids, and the address on the frontend each is fetched from, through the
 * version ({@see ShowVersionFile}), so a version is drawn with its own files whatever the document holds now.
 * Every page that shows or signs a version outside the admin area draws its files from this one address.
 */
final readonly class VersionFiles
{
    /** The frontend's address of a file as a version held it, the route `documents.versions.file` (routes/web/documentPdfs.php). */
    public const string ADDRESS = '/documents/{documentId}/versions/{versionNumber}/files/{fileId}';

    /**
     * The files of a version by their ids, which the text may name.
     *
     * @param  list<DocumentVersionFile>  $files  The files, as the API gave them.
     * @return array<string, DocumentVersionFile>
     */
    public static function byId(array $files): array
    {
        $byId = [];
        foreach ($files as $file) {
            $byId[$file->id] = $file;
        }

        return $byId;
    }

    /**
     * Their ids, the ones a version's text may name.
     *
     * @param  list<DocumentVersionFile>  $files  The files, as the API gave them.
     * @return list<string>
     */
    public static function ids(array $files): array
    {
        return array_map(static fn (DocumentVersionFile $file): string => $file->id, $files);
    }

    /**
     * The address of each file of one version, by the file's id.
     *
     * @param  string  $documentId  The document's id.
     * @param  int  $number  The version's number.
     * @return Closure(string): string
     */
    public static function address(string $documentId, int $number): Closure
    {
        return static fn (string $fileId): string => strtr(self::ADDRESS, ['{documentId}' => rawurlencode($documentId), '{versionNumber}' => (string) $number, '{fileId}' => rawurlencode($fileId)]);
    }
}
