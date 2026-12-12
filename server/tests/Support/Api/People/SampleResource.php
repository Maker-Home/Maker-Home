<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\PublicId;
use Tests\Support\Api\SampleRecord;

/**
 * A sample as an answer: one person's record, every field with its visibility class.
 */
final readonly class SampleResource implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The sample's id.
     * @param  string  $name  The name.
     * @param  string  $dateOfBirth  The date of birth.
     * @param  ?string  $note  What admins noted.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[Visibility(VisibilityClass::Private)] public string $dateOfBirth,
        #[Visibility(VisibilityClass::Admin)] public ?string $note,
    ) {}

    /**
     * The answer for a sample.
     *
     * @param  SampleRecord  $record  The sample.
     */
    public static function of(SampleRecord $record): self
    {
        return new self($record->id, $record->name, $record->dateOfBirth, null);
    }

    /**
     * The person whose fields these are.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->id;
    }
}
