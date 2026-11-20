<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Documents\DocumentBook;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\Refusal;

/**
 * Agreements for tests and the samples (docs/design.md CNT-7, AGR-1), built through the documents' own
 * operations as an admin builds one: a document for everyone and not in the menu, then signing turned on
 * over its first version, and a new version published over the one it stands at. Never by writing rows.
 *
 * The caller sets who is acting, and gives each agreement a title of its own where what one test makes must
 * not meet what another made.
 */
final readonly class AgreementFixture
{
    /**
     * @param  DocumentBook  $documents  The documents.
     * @param  AgreementDocuments  $agreements  The version an agreement stands at.
     */
    public function __construct(
        private DocumentBook $documents,
        private AgreementDocuments $agreements,
    ) {}

    /**
     * Make an agreement with its first text.
     *
     * @param  string  $title  Its title.
     * @param  string  $text  Its first version's text.
     * @param  bool  $holdsMemberships  Whether it holds memberships until it is signed, from tomorrow.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for never running out.
     * @param  ?Person  $by  Who makes it; null for the system.
     *
     * @throws \LogicException When the documents refuse it.
     */
    public function make(string $title, string $text, bool $holdsMemberships = false, ?int $signatureLifetimeDays = null, ?Person $by = null): Document
    {
        $document = self::accepted($this->documents->create(new DocumentWriting($title, $text), null, false, ActedBy::personOrSystem($by)));

        return self::accepted($this->documents->setSigning($document, $holdsMemberships, $signatureLifetimeDays, 1, null));
    }

    /**
     * Publish a new text of an agreement over the version it stands at, under the title it stands at.
     *
     * @param  Document  $agreement  The agreement.
     * @param  string  $text  The new text.
     * @param  ?string  $signAgainBy  The day by which everyone signs it again, `Y-m-d`; null for none.
     * @param  ?Person  $by  Who publishes it; null for the system.
     *
     * @throws \LogicException When the documents refuse it.
     */
    public function publish(Document $agreement, string $text, ?string $signAgainBy = null, ?Person $by = null): DocumentVersion
    {
        $current = $this->agreements->currentVersions([$agreement])[$agreement->id];

        return self::accepted($this->documents->publish($agreement, new DocumentWriting($current->title, $text), $current->number, ActedBy::personOrSystem($by), $signAgainBy, null));
    }

    /**
     * Set the terms of an agreement: whether it holds memberships, and how long a signature counts.
     *
     * @param  Document  $agreement  The agreement.
     * @param  bool  $holdsMemberships  Whether it holds memberships until it is signed.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null for never running out.
     *
     * @throws \LogicException When the documents refuse it.
     */
    public function terms(Document $agreement, bool $holdsMemberships, ?int $signatureLifetimeDays): Document
    {
        return self::accepted($this->documents->setSigning($agreement, $holdsMemberships, $signatureLifetimeDays, null, null));
    }

    /**
     * What the documents answered, or a failure naming why they refused.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $answer  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("The sample agreement was refused: {$answer->devMessage}");
        }

        return $answer;
    }
}
