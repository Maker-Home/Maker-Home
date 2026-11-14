<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Catalogue\VisibilityClass;
use App\Support\PublicId;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A stored file as an answer (docs/design.md SEC-17, SEC-62, decision 51 of the plan): sent as an
 * attachment, never shown as a page, and marked as something nothing along the way may keep. It carries
 * its type as its bytes decided it, tells the browser not to guess another (`nosniff`), and puts it in a
 * sandbox with no source of its own, so a file opened in place anyway runs nothing. Its bytes are
 * streamed as they are read, decrypted where it was kept encrypted; a file found damaged part way is cut
 * off before its last part, never sent whole. A file of a person's record names that person and the
 * class its purpose declares, so the API layer decides whether the caller is given it (SEC-10).
 */
final readonly class StoredFileDownload implements Responsable
{
    /** How the answer is marked: nothing private is kept along the way (SEC-62). */
    public const string CACHE_CONTROL = 'no-store';

    /**
     * @param  OpenedFile  $file  The file.
     * @param  string  $name  The name it is saved under, without its extension, which its type gives.
     * @param  ?PublicId  $personId  The person its record belongs to; null for a record that is no person's.
     * @param  ?VisibilityClass  $visibility  The class a caller must see of that person to be answered
     *                                        the file, as its purpose declares it; null where it declares none.
     */
    public function __construct(
        public OpenedFile $file,
        public string $name,
        public ?PublicId $personId = null,
        public ?VisibilityClass $visibility = null,
    ) {}

    /**
     * The answer: the file's bytes, streamed.
     *
     * @param  Request  $request  The request, which changes nothing.
     */
    #[\Override]
    public function toResponse(mixed $request): StreamedResponse
    {
        $file = $this->file;
        $response = new StreamedResponse(static function () use ($file): void {
            // The answer's body is the file itself, written to the output as it is read.
            $output = fopen('php://output', 'wb');
            if ($output === false) {
                throw new \RuntimeException('The answer\'s output could not be opened.');
            }
            foreach ($file->parts() as $part) {
                fwrite($output, $part);
                flush();
            }
            fclose($output);
        }, 200);
        $response->headers->set('Content-Type', $file->type->mediaType());
        $response->headers->set('Content-Length', (string) $file->sizeBytes);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $this->fileName(), $this->fallbackName()));
        $response->headers->set('Cache-Control', self::CACHE_CONTROL);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");

        return $response;
    }

    /**
     * The name it is saved under, with the extension of its type.
     */
    public function fileName(): string
    {
        $stem = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\"]+/u', ' ', $this->name));
        $stem = $stem === '' ? $this->file->fileId : $stem;

        return $stem.'.'.$this->file->type->extension();
    }

    /**
     * The name in plain letters, for a browser that reads no other.
     */
    private function fallbackName(): string
    {
        $plain = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', $this->fileName()));

        return $plain === '' || $plain === '.'.$this->file->type->extension() ? $this->file->fileId.'.'.$this->file->type->extension() : $plain;
    }
}
