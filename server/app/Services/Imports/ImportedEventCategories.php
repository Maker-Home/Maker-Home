<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Http\Requests\EventCategories\EventCategoryName;
use App\Models\EventCategories\EventCategory;
use App\Services\EventCategories\EventCategories;
use App\Services\Events\EventRepository;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;

/**
 * The categories a source event's tags bring (docs/design.md MIG-2, MIG-6), for a general event and for a
 * course the import makes from an event alike: each tag is matched, trimmed and without regard to case, to
 * a category in use of that name, and one is made where none in use or retired has it; a tag whose only
 * category of that name is retired brings none. The first {@see EventRepository::MOST_CATEGORIES} are taken in
 * the source's order. A category is made in the caller's open transaction, so a refusal of what it was made
 * for undoes it.
 */
final readonly class ImportedEventCategories
{
    /**
     * @param  EventCategories  $categories  Makes the category a tag names, where there is none.
     * @param  ValidationFactory  $validation  Holds a tag to the limits of a category's name.
     */
    public function __construct(
        private EventCategories $categories,
        private ValidationFactory $validation,
    ) {}

    /**
     * The categories some tags bring, in the source's order, with a note for each tag that brings none
     * because a category's name could not be it, and one where more were brought than an event names.
     *
     * @param  list<string>  $tags  The tags, trimmed.
     * @return array{0: list<EventCategory>, 1: list<string>}
     */
    public function of(array $tags): array
    {
        $found = [];
        $notes = [];
        foreach ($tags as $tag) {
            $name = $this->validation->make(['name' => $tag], ['name' => EventCategoryName::RULES]);
            if ($name->fails()) {
                $notes[] = 'A tag brings no category: '.$name->errors()->first();

                continue;
            }
            $named = EventCategory::query()->whereRaw('lower(trim(name)) = ?', [mb_strtolower($tag)])->orderByRaw('retired_at is not null')->orderBy('id')->get();
            $inUse = $named->first(static fn (EventCategory $category): bool => $category->retired_at === null);
            if ($inUse === null && $named->isNotEmpty()) {
                continue;
            }
            $category = $inUse ?? $this->categories->create($tag);
            $found[$category->id] ??= $category;
        }
        $found = array_values($found);
        if (count($found) > EventRepository::MOST_CATEGORIES) {
            $notes[] = 'It has more than '.EventRepository::MOST_CATEGORIES.' tags, so only the first '.EventRepository::MOST_CATEGORIES.' are its categories here.';
            $found = array_slice($found, 0, EventRepository::MOST_CATEGORIES);
        }

        return [$found, $notes];
    }
}
