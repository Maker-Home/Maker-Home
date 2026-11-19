<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\ShownWith;
use App\Support\People\OrientationPhotoView;
use App\Support\PublicId;

/**
 * A person's orientation photo on record, as their record gives it (docs/design.md MEM-13, MEM-22): when
 * the picture was taken and by whom. Never the picture, which is its own read.
 */
final readonly class OrientationPhoto
{
    /**
     * @param  \DateTimeInterface  $takenAt  When the picture on record now was taken.
     * @param  ?PersonSummary  $takenBy  Who took it; null where nobody is recorded, an integration key took it, or the caller may not see their name.
     * @param  ?PublicId  $takenByIntegrationKeyId  The integration key that took it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public \DateTimeInterface $takenAt,
        public ?PersonSummary $takenBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $takenByIntegrationKeyId = null,
    ) {}

    /**
     * The answer for a photo, or null for none.
     *
     * @param  ?OrientationPhotoView  $view  The photo as read; null where there is none.
     */
    public static function of(?OrientationPhotoView $view): ?self
    {
        return $view === null ? null : new self($view->takenAt, $view->takenBy === null ? null : PersonSummary::of($view->takenBy), $view->takenByIntegrationKeyId);
    }
}
