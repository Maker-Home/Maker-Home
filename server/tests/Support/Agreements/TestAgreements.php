<?php

declare(strict_types=1);

namespace Tests\Support\Agreements;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Files\StoredFiles;
use Database\Fixtures\AgreementFixture;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The agreements a test makes and reads (docs/design.md CNT-7, AGR-1): a document that must be signed, made,
 * given terms and a new version through the documents' own operations ({@see AgreementFixture}), and read
 * as the agreements part reads it ({@see AgreementDocuments}). The writer is made for each write and leaves the
 * files' service unmade where it found it so, so a test that puts a storage plugin in use after making an
 * agreement is given the files' service with that plugin. The test sets who is acting.
 */
final readonly class TestAgreements
{
    /**
     * @param  Container  $container  Makes the writer when it is first used.
     * @param  AgreementDocuments  $agreements  Reads them.
     */
    public function __construct(
        private Container $container,
        private AgreementDocuments $agreements,
    ) {}

    /**
     * Make an agreement with its first text.
     *
     * @param  string  $title  Its title.
     * @param  string  $text  Its first version's text.
     * @param  list<AgreementRequiredFor>  $requiredFor  What it is required for; membership holds memberships from tomorrow.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for never running out.
     */
    public function create(string $title, string $text, array $requiredFor = [], ?int $signatureLifetimeDays = null): Document
    {
        return $this->leavingNoFiles(fn (): Document => $this->made()->make($title, $text, $requiredFor, $signatureLifetimeDays));
    }

    /**
     * Publish a new text of an agreement, under the title it stands at.
     *
     * @param  Document  $agreement  The agreement.
     * @param  string  $text  The new text, which differs from the one it stands at.
     * @param  ?string  $signAgainBy  The day by which everyone signs it again, `Y-m-d`; null for none.
     */
    public function publish(Document $agreement, string $text, ?string $signAgainBy = null): DocumentVersion
    {
        return $this->leavingNoFiles(fn (): DocumentVersion => $this->made()->publish($agreement, $text, $signAgainBy));
    }

    /**
     * Set an agreement's terms.
     *
     * @param  Document  $agreement  The agreement.
     * @param  list<AgreementRequiredFor>  $requiredFor  What it is required for, whole.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for never running out.
     */
    public function change(Document $agreement, array $requiredFor, ?int $signatureLifetimeDays): Document
    {
        return $this->leavingNoFiles(fn (): Document => $this->made()->terms($agreement, $requiredFor, $signatureLifetimeDays));
    }

    /**
     * Do some work while some agreements are required for everything given (AGR-4), and then required for what
     * they were before: an agreement required for classes and events, or for entering the building and using
     * tools, is asked by every class, event, door and tool of the run's database, so none is left so.
     *
     * @template TResult
     *
     * @param  list<array{0: Document, 1: list<AgreementRequiredFor>}>  $ticks  Each agreement with what it is required for.
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    public function whileRequired(array $ticks, \Closure $work): mixed
    {
        $before = [];
        try {
            foreach ($ticks as [$agreement, $uses]) {
                $before[] = [$agreement, $agreement->requiredFor()];
                $this->changeIn($agreement, $uses);
            }

            return $work();
        } finally {
            foreach ($before as [$agreement, $uses]) {
                $this->changeIn($agreement, $uses);
            }
        }
    }

    /**
     * An agreement that asks to be signed, by its document's id; null for none.
     *
     * @param  string  $documentId  The id.
     */
    public function find(string $documentId): ?Document
    {
        return $this->agreements->find($documentId);
    }

    /**
     * One version of an agreement by its number, or null.
     *
     * @param  Document  $agreement  The agreement.
     * @param  int  $number  The number.
     */
    public function findVersion(Document $agreement, int $number): ?DocumentVersion
    {
        return $this->agreements->findVersion($agreement, $number);
    }

    /**
     * The current version of each of some agreements.
     *
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, DocumentVersion> By the agreements' row keys.
     */
    public function currentVersions(array $agreements): array
    {
        return $this->agreements->currentVersions($agreements);
    }

    /**
     * The agreement a version is of.
     *
     * @param  DocumentVersion  $version  The version.
     */
    public function agreementOf(DocumentVersion $version): Document
    {
        return $this->agreements->agreementOf($version);
    }

    /**
     * Do a write, and where the files' service was not made before it, forget the one it made: the documents'
     * writer makes it, and a test that puts a storage plugin in use later is given it made with that plugin.
     *
     * @template TAnswer
     *
     * @param  \Closure(): TAnswer  $write  The write.
     * @return TAnswer
     */
    private function leavingNoFiles(\Closure $write): mixed
    {
        $made = $this->container->resolved(StoredFiles::class);
        try {
            return $write();
        } finally {
            if (! $made) {
                $this->container->forgetInstance(StoredFiles::class);
            }
        }
    }

    /**
     * Set what an agreement is required for, keeping how long a signature counts, in a transaction.
     *
     * @param  Document  $agreement  The agreement.
     * @param  list<AgreementRequiredFor>  $uses  What it is required for.
     */
    private function changeIn(Document $agreement, array $uses): void
    {
        $this->container->make(ConnectionResolverInterface::class)->connection()->transaction(fn (): Document => $this->change($agreement, $uses, $agreement->signing_lifetime_days));
    }

    /**
     * The writer, made now.
     */
    private function made(): AgreementFixture
    {
        return $this->container->make(AgreementFixture::class);
    }
}
