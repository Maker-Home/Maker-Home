<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\People\PrivatePhotoView;

/**
 * A person's private photo on record, as their record gives it (docs/design.md MEM-13, MEM-22): when
 * the picture was taken and by whom. Never the picture, which is its own read.
 */
final readonly class PrivatePhoto
{
    /**
     * @param  \DateTimeInterface  $takenAt  When the picture on record now was taken.
     * @param  ?Reference  $takenBy  Who took it; null where nobody is recorded, an integration key took it, or the caller is not signed in.
     * @param  ?Reference  $takenByIntegrationKey  The integration key that took it, where a key did; null otherwise.
     */
    public function __construct(
        public \DateTimeInterface $takenAt,
        #[References('person')] public ?Reference $takenBy,
        #[References('integrationKey')] public ?Reference $takenByIntegrationKey = null,
    ) {}

    /**
     * The answer for a photo, or null for none.
     *
     * @param  ?PrivatePhotoView  $view  The photo as read; null where there is none.
     */
    public static function of(?PrivatePhotoView $view): ?self
    {
        return $view === null ? null : new self($view->takenAt, $view->takenBy === null ? null : Reference::of($view->takenBy), $view->takenByIntegrationKey);
    }
}
