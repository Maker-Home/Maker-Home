<?php

declare(strict_types=1);

namespace App\Services\Directory;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonAges;
use App\Enums\People\ContactPointKind;
use App\Models\Directory\DirectoryListing;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Services\People\PersonPhotos;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Directory\ListingChoices;
use App\Support\Directory\ShownEntry;
use App\Support\Directory\ShownField;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The member directory (docs/design.md DIR-1 to DIR-4, D187): each person's choices, and the one answer
 * to what the directory shows of whom. Every read of the directory asks {@see shownOf()}, so a search, an
 * entry and an entry's photo cannot disagree.
 *
 * A person shows only while they chose to be listed and stand in good standing or grace now (DIR-4), and
 * then shows their name and what they chose of the rest: their photo, the email address their messages
 * go to while it works, and their values of the fields offered in the directory that they chose. A
 * person not known to be an adult shows their name alone, whatever they chose (D187, R75). Anyone else is
 * shown nowhere, and nothing says they exist: a search leaves them out before a page is cut, and gives no
 * count.
 *
 * A search reads listed people in name order in chunks, keeping those {@see shownOf()} shows and whose
 * shown name or values hold every word asked, until it has a page or has read {@see SCAN_LIMIT} people;
 * it then gives the page it has, perhaps short, with a cursor to read on from.
 */
final readonly class DirectoryListings
{
    /** The most listed people one search reads to find a page. */
    public const int SCAN_LIMIT = 500;

    /**
     * @param  ConnectionInterface  $database  The transaction a change runs in.
     * @param  MembershipStandings  $standings  Who stands in good standing or grace now.
     * @param  PersonAges  $ages  Who is known to be an adult.
     * @param  PersonPhotos  $photos  Who has a photo.
     * @param  CursorPager  $pager  Seals and opens a search's cursor.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipStandings $standings,
        private PersonAges $ages,
        private PersonPhotos $photos,
        private CursorPager $pager,
    ) {}

    /**
     * A person's choices: those they made, or none.
     *
     * @param  Person  $person  The person.
     */
    public function choicesOf(Person $person): ListingChoices
    {
        $listing = DirectoryListing::query()->where('person_id', $person->id)->first();
        if ($listing === null) {
            return ListingChoices::none();
        }

        return new ListingChoices($listing->listed, $listing->show_photo, $listing->show_email, $listing->show_certifications, $this->shownKeys($person));
    }

    /**
     * Make a person's choices, in place of those they had, under a lock on the person. The fields named
     * are those whose values show; every other value of theirs is not shown.
     *
     * @param  Person  $person  The person.
     * @param  ListingChoices  $choices  Their choices.
     * @return ListingChoices|Refusal The choices as kept; a refusal with code `malformed` naming, by its
     *                                place in `shownFields`, each field that is not offered in the
     *                                directory or that the person has no value of, and nothing changed.
     */
    public function choose(Person $person, ListingChoices $choices): ListingChoices|Refusal
    {
        return $this->database->transaction(function () use ($person, $choices): ListingChoices|Refusal {
            Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $values = $this->offeredValues($person);
            $problems = [];
            foreach ($choices->shownFields as $index => $key) {
                if (! isset($values[$key])) {
                    $problems["shownFields.{$index}"] = 'This is not a field offered in the directory that this person has a value of.';
                }
            }
            if ($problems !== []) {
                return StandardRefusals::malformed($problems);
            }
            $listing = DirectoryListing::query()->where('person_id', $person->id)->first() ?? new DirectoryListing(['person_id' => $person->id]);
            $listing->fill(['listed' => $choices->listed, 'show_photo' => $choices->showPhoto, 'show_email' => $choices->showEmail, 'show_certifications' => $choices->showCertifications]);
            if (! $listing->exists || $listing->isDirty()) {
                $listing->save();
            }
            $chosen = array_map(static fn (string $key): int => $values[$key]->profile_field_id, $choices->shownFields);
            foreach (ProfileFieldValue::query()->where('person_id', $person->id)->orderBy('id')->get() as $value) {
                $value->shown_in_directory = in_array($value->profile_field_id, $chosen, true);
                if ($value->isDirty()) {
                    $value->save();
                }
            }

            return $this->choicesOf($person);
        });
    }

    /**
     * What the directory shows now of each of some people: only those it shows at all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ShownEntry> By the people's row keys, those shown alone, in the order given.
     */
    public function shownOf(array $people): array
    {
        $people = array_values(array_filter($people, static fn (Person $person): bool => ! $person->isMerged()));
        if ($people === []) {
            return [];
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $listings = DirectoryListing::query()->whereIn('person_id', $keys)->where('listed', true)->get()->keyBy('person_id');
        $listed = array_values(array_filter($people, static fn (Person $person): bool => $listings->has($person->id)));
        if ($listed === []) {
            return [];
        }
        $standings = $this->standings->peopleNow($listed);
        $listedKeys = array_map(static fn (Person $person): int => $person->id, $listed);
        $photos = $this->photos->holders($listedKeys);
        $emails = $this->emailsOf($listedKeys);
        $fields = $this->shownFieldsOf($listedKeys);
        $shown = [];
        foreach ($listed as $person) {
            $standing = $standings[$person->id] ?? null;
            $listing = $listings->get($person->id);
            if ($standing === null || ! $standing->isMember() || ! $listing instanceof DirectoryListing) {
                continue;
            }
            if (! $this->ages->isKnownAdult($person)) {
                $shown[$person->id] = new ShownEntry($person, false, null, [], true);

                continue;
            }
            $shown[$person->id] = new ShownEntry(
                $person,
                $listing->show_photo && isset($photos[$person->id]),
                $listing->show_email ? ($emails[$person->id] ?? null) : null,
                $fields[$person->id] ?? [],
                false,
            );
        }

        return $shown;
    }

    /**
     * One page of the people the directory shows whose shown name or values hold every word, in name order.
     *
     * @param  list<string>  $words  The words, each found ignoring case; none for everyone shown.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ShownEntry>|Refusal A refusal with code `malformed` for a cursor this search did not give.
     */
    public function search(array $words, PageRequest $page): Page|Refusal
    {
        $cursor = null;
        if ($page->cursor !== null) {
            $cursor = $this->pager->open($page->cursor);
            if ($cursor === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this search gave out.']);
            }
        }
        $query = $this->candidates($words);
        $kept = [];
        $read = 0;
        while (true) {
            $chunk = min(self::SCAN_LIMIT - $read, max($page->limit, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this search gave out.']);
            }
            /** @var list<Person> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $shown = $this->shownOf($rows);
            foreach ($rows as $index => $person) {
                $entry = $shown[$person->id] ?? null;
                if ($entry === null || ! $entry->matches($words)) {
                    continue;
                }
                $kept[] = $entry;
                if (count($kept) === $page->limit) {
                    $last = $index === count($rows) - 1 && ! $paginator->hasMorePages();

                    return new Page($kept, $last ? null : $this->pager->seal($this->pager->cursorAfter($paginator, $person)));
                }
            }
            $next = $paginator->hasMorePages() && $rows !== [] ? $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]) : null;
            if ($next === null) {
                return new Page($kept, null);
            }
            if ($read >= self::SCAN_LIMIT) {
                return new Page($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * The people listed who might match the words, by name and then row key: a word found in the name or
     * in a value chosen for the directory. What is shown of each is decided after, by {@see shownOf()}.
     *
     * @param  list<string>  $words  The words.
     * @return Builder<Person>
     */
    private function candidates(array $words): Builder
    {
        $query = Person::query()->whereNull('merged_into_person_id')
            ->whereIn('id', DirectoryListing::query()->select('person_id')->where('listed', true));
        foreach ($words as $word) {
            $pattern = '%'.addcslashes($word, '\\%_').'%';
            $query->where(static function (Builder $inner) use ($pattern): void {
                $inner->where('name', 'ilike', $pattern)
                    ->orWhereIn('id', ProfileFieldValue::query()->select('person_id')->where('shown_in_directory', true)->where('value', 'ilike', $pattern));
            });
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /**
     * The keys of the fields offered in the directory whose values a person chose to show, in key order.
     *
     * @param  Person  $person  The person.
     * @return list<string>
     */
    private function shownKeys(Person $person): array
    {
        $keys = [];
        foreach ($this->shownFieldsOf([$person->id])[$person->id] ?? [] as $field) {
            $keys[] = $field->key;
        }

        return $keys;
    }

    /**
     * A person's values of the fields offered in the directory, by the fields' keys.
     *
     * @param  Person  $person  The person.
     * @return array<string, ProfileFieldValue>
     */
    private function offeredValues(Person $person): array
    {
        $values = ProfileFieldValue::query()->where('person_id', $person->id)->get()->keyBy('profile_field_id');
        $offered = [];
        foreach (ProfileField::query()->whereIn('id', $values->keys()->all())->get() as $field) {
            $value = $values->get($field->id);
            if ($field->showsInDirectory() && $value instanceof ProfileFieldValue) {
                $offered[$field->key] = $value;
            }
        }

        return $offered;
    }

    /**
     * The values each of some people chose to show, of the fields offered in the directory now, in the
     * fields' key order.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, list<ShownField>> By the people's row keys.
     */
    private function shownFieldsOf(array $personKeys): array
    {
        $values = ProfileFieldValue::query()->whereIn('person_id', $personKeys)->where('shown_in_directory', true)->get();
        if ($values->isEmpty()) {
            return [];
        }
        $fields = ProfileField::query()->whereIn('id', $values->pluck('profile_field_id')->unique()->values()->all())->orderBy('key')->get();
        $shown = [];
        foreach ($fields as $field) {
            if (! $field->showsInDirectory()) {
                continue;
            }
            foreach ($values as $value) {
                if ($value->profile_field_id === $field->id) {
                    $shown[$value->person_id][] = new ShownField($field->key, $field->name, $value->value);
                }
            }
        }

        return $shown;
    }

    /**
     * The email address each of some people's messages go to, where it works.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, string> By the people's row keys.
     */
    private function emailsOf(array $personKeys): array
    {
        $emails = [];
        foreach (ContactPoint::query()->whereIn('person_id', $personKeys)->where('kind', ContactPointKind::Email->value)
            ->where('for_messages', true)->whereNull('not_working_reason')->orderBy('id')->get() as $point) {
            $emails[$point->person_id] ??= $point->value;
        }

        return $emails;
    }
}
