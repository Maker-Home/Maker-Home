<?php

declare(strict_types=1);

namespace App\Services\Directory;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Directory\DirectoryListing;
use App\Models\People\PersonOrientationPhoto;
use App\Models\People\PersonPhoto;
use App\Models\People\ProfileFieldValue;
use App\Services\People\PersonOrientationPhotos;
use App\Services\People\PersonPhotos;
use App\Services\People\TakenColumns;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references to people of a person's own fields, their two photos and their directory listing, for a
 * merge (docs/design.md MEM-14, MEM-13, DIR-1). Each is one to a person, or one to a person and a field,
 * so where both people have one the kept person's stays and the merged person's is removed, through the
 * audit path, a photo's file first; where only the merged person has one it moves to the person kept, the
 * orientation photo as the photo a person gives, and every orientation photo the merged person took names
 * the person kept as its taker. When a photo was taken is never changed by a merge. A
 * listing that moves keeps its choices, and the values it shows stay shown. Where the kept person has a
 * listing of their own, theirs stays and the values that move are not shown, since the kept person never
 * chose them. Nothing refuses a merge.
 */
final readonly class DirectoryReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PersonPhotos  $photos  Removes a photo with its file.
     * @param  PersonOrientationPhotos  $orientationPhotos  Removes an orientation photo with its file.
     * @param  TakenColumns  $takenColumns  Whether an orientation photo keeps who took it yet.
     */
    public function __construct(
        private PersonPhotos $photos,
        private PersonOrientationPhotos $orientationPhotos,
        private TakenColumns $takenColumns,
    ) {}

    /**
     * Nothing of these stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move, or remove where the kept person has one already, each value, the two photos and the listing.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        $keptFields = ProfileFieldValue::query()->where('person_id', $to)->pluck('profile_field_id')->map(static fn (mixed $id): int => (int) $id)->all();
        $keptListing = DirectoryListing::query()->where('person_id', $to)->exists();
        foreach (ProfileFieldValue::query()->where('person_id', $from)->orderBy('id')->get() as $value) {
            if (in_array($value->profile_field_id, $keptFields, true)) {
                $value->delete();

                continue;
            }
            $value->person_id = $to;
            if ($keptListing) {
                $value->shown_in_directory = false;
            }
            $value->save();
        }
        $photo = PersonPhoto::query()->where('person_id', $from)->first();
        if ($photo !== null && PersonPhoto::query()->where('person_id', $to)->exists()) {
            $this->photos->removeRecord($photo);
        } elseif ($photo !== null) {
            $photo->person_id = $to;
            $photo->save();
        }
        $orientation = PersonOrientationPhoto::query()->where('person_id', $from)->first();
        if ($orientation !== null && PersonOrientationPhoto::query()->where('person_id', $to)->exists()) {
            $this->orientationPhotos->removeRecord($orientation);
        } elseif ($orientation !== null) {
            $orientation->person_id = $to;
            $orientation->save();
        }
        if ($this->takenColumns->areThere()) {
            foreach (PersonOrientationPhoto::query()->where('taken_by_person_id', $from)->orderBy('id')->get() as $taken) {
                $taken->taken_by_person_id = $to;
                $taken->save();
            }
        }
        $listing = DirectoryListing::query()->where('person_id', $from)->first();
        if ($listing !== null && $keptListing) {
            $listing->delete();
        } elseif ($listing !== null) {
            $listing->person_id = $to;
            $listing->save();
        }
    }
}
