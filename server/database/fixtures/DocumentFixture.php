<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentRepository;
use App\Support\ActedBy;
use App\Support\Documents\DocumentFileName;
use App\Support\Documents\DocumentWriting;
use App\Support\Files\FileRefused;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;

/**
 * Documents and their files for tests (docs/codingStandards.md, Tests), built through the documents part's
 * services as an operation would build them, never by writing rows.
 *
 * Every document's title carries a random tail, so what one test makes never meets what another made. The
 * caller sets who is acting, and for a file, the storage plugin in use.
 */
final readonly class DocumentFixture
{
    /** A PNG's first bytes, which a picture begins with. */
    public const string PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR";

    /**
     * @param  DocumentRepository  $repository  The documents.
     * @param  DocumentFiles  $files  Their files.
     * @param  RandomSource  $random  The tail of every title.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentFiles $files,
        private RandomSource $random,
    ) {}

    /**
     * A document for a set of people, or for everyone.
     *
     * @param  ?PeopleSetChoice  $audience  Who it is for; null for everyone.
     * @param  string  $body  What it says.
     * @param  ?Person  $by  Who made it; null for the system.
     *
     * @throws \LogicException When the audience names nothing on record.
     */
    public function document(?PeopleSetChoice $audience = null, string $body = "# Sample\n\nA sample page.", ?Person $by = null): Document
    {
        $document = $this->repository->create(new DocumentWriting('Sample page '.bin2hex($this->random->bytes(4)), $body), $audience, true, ActedBy::personOrSystem($by));
        if ($document instanceof Refusal) {
            throw new \LogicException("The sample page was refused: {$document->devMessage}");
        }

        return $document;
    }

    /**
     * A document that must be signed, an agreement: a document for everyone, then signing turned on with the
     * terms given, as the operation turns it on.
     *
     * @param  list<AgreementRequiredFor>  $requiredFor  What it is required for; membership holds memberships from tomorrow.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for never running out.
     *
     * @throws \LogicException When signing is refused.
     */
    public function agreement(array $requiredFor = [], ?int $signatureLifetimeDays = null): Document
    {
        $signed = $this->repository->setSigning($this->document(), $requiredFor, $signatureLifetimeDays, null);
        if ($signed instanceof Refusal) {
            throw new \LogicException("Signing the sample page was refused: {$signed->devMessage}");
        }

        return $signed;
    }

    /**
     * A picture put on a document at a name.
     *
     * @param  Document  $document  The document.
     * @param  string  $name  The name.
     * @param  ?string  $bytes  What it holds; a small PNG when null.
     * @return array{0: DocumentFile, 1: StoredFile}
     *
     * @throws \LogicException When the file is refused.
     */
    public function file(Document $document, string $name = 'picture.png', ?string $bytes = null): array
    {
        $content = new \SplTempFileObject;
        $content->fwrite($bytes ?? self::PNG.$this->random->bytes(500));
        $content->rewind();
        $put = $this->files->put($document, new DocumentFileName($name), $content, ActedBy::system(), null);
        if ($put instanceof FileRefused || $put instanceof Refusal) {
            throw new \LogicException('The sample file was refused.');
        }

        return $put;
    }
}
