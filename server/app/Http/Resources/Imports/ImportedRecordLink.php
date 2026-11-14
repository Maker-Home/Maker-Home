<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Models\Imports\ImportLink;
use App\Support\PublicId;

/**
 * A link from a source's record of a person to the person here, as the API gives it (docs/design.md MIG-3).
 */
final readonly class ImportedRecordLink
{
    /**
     * @param  PublicId  $id  The link's id.
     * @param  PublicId  $pluginId  The import source.
     * @param  string  $sourceReference  The source's own id for the record.
     * @param  PublicId  $personId  The person the record is linked to.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public string $sourceReference,
        public PublicId $personId,
    ) {}

    /**
     * The answer for a link to a person.
     *
     * @param  ImportLink  $link  The link.
     * @param  PublicId  $pluginId  Its source's id.
     * @param  PublicId  $personId  The person's id.
     */
    public static function of(ImportLink $link, PublicId $pluginId, PublicId $personId): self
    {
        return new self($link->publicId(), $pluginId, $link->source_reference, $personId);
    }
}
