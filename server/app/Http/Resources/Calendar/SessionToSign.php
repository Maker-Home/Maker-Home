<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A document that must be signed that a session asks and a person has still to sign (EVT-12, AGR-5, CNT-7): the
 * id of the document that must be signed, the number of its current version, the one signed, and that version's title,
 * so a screen names it and offers it to be signed, then or later, without reading its words. It holds no registration
 * back, and it is named until they sign it. It is shown to whoever must sign it, and to a caller who reads that person's
 * registration.
 */
#[Example(['documentId' => 'Jx4pS9mC', 'versionNumber' => 2, 'title' => 'Shop safety agreement'])]
final readonly class SessionToSign
{
    /**
     * @param  PublicId  $documentId  The document that must be signed, the agreement, whose version is read and signed.
     * @param  int  $versionNumber  The number of its current version, the one signed.
     * @param  string  $title  The title of that version, the document's name as the person signing it reads it.
     */
    public function __construct(
        public PublicId $documentId,
        public int $versionNumber,
        #[Derived] public string $title,
    ) {}

    /**
     * The answer for an agreement named by its document's stored id.
     *
     * @param  array{documentId: string, versionNumber: int, title: string}  $one  The document's public id, as stored, the number of its current version and that version's title.
     *
     * @throws \LogicException When the id is not a public id, which no stored id is not.
     */
    public static function of(array $one): self
    {
        $id = PublicId::fromText($one['documentId']);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A stored id is a public id.');
        }

        return new self($id, $one['versionNumber'], $one['title']);
    }
}
