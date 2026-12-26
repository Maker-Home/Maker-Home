<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\People\PrivatePhotoView;

/**
 * A person's private photo on record, as their record gives it (MEM-13, MEM-22): when
 * the picture was taken, by whom, and the address of its read. Never the picture, which is its own read.
 */
#[Example(['takenAt' => '2030-05-04T18:30:00Z', 'url' => 'https://server.example.org/api/v1/people/Bs5kD8tL/privatePhoto?v=8b1c2d3e4f5a6b7c'])]
final readonly class PrivatePhoto
{
    /**
     * @param  \DateTimeInterface  $takenAt  When the picture on record now was taken.
     * @param  ?Reference  $takenBy  Who took it; null where nobody is recorded, an integration key took it, or the caller is not signed in.
     * @param  ?Reference  $takenByIntegrationKey  The integration key that took it, where a key did; null otherwise.
     * @param  string  $url  The address of the picture: readPersonPrivatePhoto for the person on this server, whose query changes when the picture does, so a changed picture is a new address. Given to whoever is told the photo is on record; the read gives the picture to the person, their instructor and an admin who views people.
     */
    public function __construct(
        public \DateTimeInterface $takenAt,
        #[References('person')] public ?Reference $takenBy,
        #[References('integrationKey')] public ?Reference $takenByIntegrationKey,
        #[Format(StringFormat::Uri)] public string $url,
    ) {}

    /**
     * The answer for a photo, or null for none.
     *
     * @param  ?PrivatePhotoView  $view  The photo as read; null where there is none.
     */
    public static function of(?PrivatePhotoView $view): ?self
    {
        return $view === null ? null : new self($view->takenAt, $view->takenBy === null ? null : Reference::of($view->takenBy), $view->takenByIntegrationKey, $view->url ?? throw new \LogicException('A private photo is answered with the address of its read.'));
    }
}
