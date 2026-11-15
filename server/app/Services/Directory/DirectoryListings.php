<?php

declare(strict_types=1);

namespace App\Services\Directory;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonAges;
use App\Enums\People\ContactPointKind;
use App\Enums\People\DirectoryAgeReason;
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
 * The member directory (docs/design.md DIR-1 to DIR-4): each person's choices, and the one answer to what
 * the directory shows of whom. Every read of the directory asks {@see shownOf()}, so a search, an entry
 * and an entry's photo cannot disagree.
 *
 * A person shows only while they chose to be listed and stand in good standing or grace now (DIR-4), and
 * then shows their name and what they chose of the rest: their photo, the email address their messages
 * go to while it works, and their values of the fields offered in the directory that they chose. A
 * person not known to be an adult, under 18 or with no date of birth on record, shows nothing at all,
 * whatever they chose (D231): {@see ageReasonOf()} says why, to them alone, and their choices are kept,
 * so they show as they chose the day they are known to be 18. Anyone not shown is shown nowhere, and
 * nothing says they exist: a search leaves them out before a page is cut, and gives no count.
 *
 * A search reads every listed person in name order, in chunks, and matches the words only against what
 * {@see shownOf()} shows of each, so the query itself filters on being listed and on nothing searched
 * for. It reads on until it has a page and one more shown match, or has read {@see SCAN_LIMIT} people,
 * or has read everyone. A cursor is given only when a further shown match was found, or when the walk
 * stopped at its limit of people read, which depends on how many are listed and on nothing the caller
 * typed: so neither a page nor a cursor tells of a person or a value the directory does not show.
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
     * @param  int  $scanLimit  The most listed people one search reads, {@see SCAN_LIMIT} but where a test
     *                          walks past it with fewer.
     */
    public function __construct(
        private ConnectionInterface $database,
        private MembershipStandings $standings,
        private PersonAges $ages,
        private PersonPhotos $photos,
        private CursorPager $pager,
        private int $scanLimit = self::SCAN_LIMIT,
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
     *                                directory or that the person has no value of, and nothing changed;
     *                                `notFound` where the person was merged into another while the call
     *                                waited for the lock (MEM-14).
     */
    public function choose(Person $person, ListingChoices $choices): ListingChoices|Refusal
    {
        return $this->database->transaction(function () use ($person, $choices): ListingChoices|Refusal {
            if (Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() === null) {
                return StandardRefusals::notFound();
            }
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
            if ($standing === null || ! $standing->isMember() || ! $listing instanceof DirectoryListing || $this->ageReasonOf($person) !== null) {
                continue;
            }
            $shown[$person->id] = new ShownEntry(
                $person,
                $listing->show_photo && isset($photos[$person->id]),
                $listing->show_email ? ($emails[$person->id] ?? null) : null,
                $fields[$person->id] ?? [],
            );
        }

        return $shown;
    }

    /**
     * Why the person's age keeps them out of the directory, whatever they chose: no date of birth on
     * record, or under 18 today in the organization's time zone (D231).
     *
     * @param  Person  $person  The person.
     * @return ?DirectoryAgeReason Null where they are known to be 18 or older.
     */
    public function ageReasonOf(Person $person): ?DirectoryAgeReason
    {
        if ($person->dateOfBirth() === null) {
            return DirectoryAgeReason::NoDateOfBirth;
        }

        return $this->ages->isKnownAdult($person) ? null : DirectoryAgeReason::Under18;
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
        $query = $this->listed();
        $kept = [];
        $afterKept = null;
        $read = 0;
        while (true) {
            $chunk = min($this->scanLimit - $read, max($page->limit + 1, 100));
            try {
                $paginator = (clone $query)->cursorPaginate($chunk, ['*'], 'cursor', $cursor);
            } catch (\UnexpectedValueException) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this search gave out.']);
            }
            /** @var list<Person> $rows */
            $rows = array_values($paginator->items());
            $read += count($rows);
            $shown = $this->shownOf($rows);
            foreach ($rows as $person) {
                $entry = $shown[$person->id] ?? null;
                if ($entry === null || ! $entry->matches($words)) {
                    continue;
                }
                if (count($kept) === $page->limit && $afterKept !== null) {
                    // A further shown match: the page is whole, and there is more to read.
                    return new Page($kept, $this->pager->seal($afterKept));
                }
                $kept[] = $entry;
                $afterKept = $this->pager->cursorAfter($paginator, $person);
            }
            if (! $paginator->hasMorePages() || $rows === []) {
                return new Page($kept, null);
            }
            $next = $this->pager->cursorAfter($paginator, $rows[count($rows) - 1]);
            if ($read >= $this->scanLimit) {
                return new Page($kept, $this->pager->seal($next));
            }
            $cursor = $next;
        }
    }

    /**
     * Every person listed, by name and then row key, whatever they are searched for: what is shown of each,
     * and whether it matches, is decided after, by {@see shownOf()}.
     *
     * @return Builder<Person>
     */
    private function listed(): Builder
    {
        return Person::query()->whereNull('merged_into_person_id')
            ->whereIn('id', DirectoryListing::query()->select('person_id')->where('listed', true))
            ->orderBy('name')->orderBy('id');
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
