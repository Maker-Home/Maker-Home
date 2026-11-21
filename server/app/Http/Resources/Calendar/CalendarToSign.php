<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\PublicId;

/**
 * A document that must be signed that an event asks and the signed-in caller has still to sign (docs/design.md R574, AGR-5, CNT-7): the
 * id of the document that must be signed and the number of its current version, the one signed, so a
 * screen offers it to be signed, then or later, without reading any words. It holds no registration back, and it is named until they sign it.
 */
final readonly class CalendarToSign
{
    /**
     * @param  PublicId  $documentId  The document that must be signed, the agreement, whose version is read and signed.
     * @param  int  $versionNumber  The number of its current version, the one signed.
     */
    public function __construct(
        public PublicId $documentId,
        public int $versionNumber,
    ) {}

    /**
     * The answer for an agreement named by its document's stored id.
     *
     * @param  string  $documentId  The document's public id, as stored.
     * @param  int  $versionNumber  The number of its current version.
     *
     * @throws \LogicException When the id is not a public id, which no stored id is not.
     */
    public static function of(string $documentId, int $versionNumber): self
    {
        $id = PublicId::fromText($documentId);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A stored id is a public id.');
        }

        return new self($id, $versionNumber);
    }
}
