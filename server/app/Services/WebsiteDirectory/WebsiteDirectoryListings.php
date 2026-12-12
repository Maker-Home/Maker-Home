<?php

declare(strict_types=1);

namespace App\Services\WebsiteDirectory;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonAges;
use App\Enums\People\WebsiteDirectoryAgeReason;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;
use App\Services\People\PersonPhotos;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\SectionPager;
use App\Support\Api\StandardRefusals;
use App\Support\Files\PictureAddresses;
use App\Support\Refusal;
use App\Support\WebsiteDirectory\ListingChoices;
use App\Support\WebsiteDirectory\ShownEntry;
use App\Support\WebsiteDirectory\ShownField;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The website directory (docs/design.md DIR-1 to DIR-4): each person's choices, and the one answer to what
 * the website directory shows of whom. Every read of the website directory asks {@see shownOf()}, so a search, an entry
 * and an entry's photo cannot disagree.
 *
 * A person shows only while they chose to be listed and stand in good standing or grace now (DIR-4), and
 * then shows their name and what they chose of the rest: their photo and their values of the fields
 * offered in the website directory that they chose, among them pronouns where the organization offers such a field.
 * It never shows an email address (D298). A person not known to be an adult, under 18 or with no date of
 * birth on record, shows nothing at all, whatever they chose (D231): {@see ageReasonOf()} says why, to them alone, and their choices are kept,
 * so they show as they chose the day they are known to be 18. Anyone not shown is shown nowhere, and
 * nothing says they exist: a search leaves them out before a page is cut, and gives no count.
 *
 * A search reads every listed person in name order, {@see BATCH} at a time, and matches the words only
 * against what {@see shownOf()} shows of each, so the query itself filters on being listed and on nothing
 * searched for. Every shown match is kept, and only then is the page cut from them (API-5): so every
 * page but the last is full, and neither a page nor a cursor tells of a person or a value the website
 * directory does not show.
 */
final readonly class WebsiteDirectoryListings
{
    /** How many listed people a search reads at once. */
    private const int BATCH = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  MembershipStatuses  $standings  Who stands in good standing or grace now.
     * @param  PersonAges  $ages  Who is known to be an adult.
     * @param  PersonPhotos  $photos  Who has a photo.
     * @param  SectionPager  $sections  Pages the shown matches, held whole.
     * @param  PictureAddresses  $addresses  The address of each photo that shows.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipStatuses $standings,
        private PersonAges $ages,
        private PersonPhotos $photos,
        private SectionPager $sections,
        private PictureAddresses $addresses,
    ) {}

    /**
     * A person's choices: those they made, or none.
     *
     * @param  Person  $person  The person.
     */
    public function choicesOf(Person $person): ListingChoices
    {
        $listing = WebsiteDirectoryListing::query()->where('person_id', $person->id)->first();
        if ($listing === null) {
            return ListingChoices::none();
        }

        return new ListingChoices($listing->listed, $listing->show_photo, $listing->show_certifications, $this->shownKeys($person));
    }

    /**
     * Make a person's choices, in place of those they had, under a lock on the person. The fields named
     * are those whose values show; every other value of theirs is not shown.
     *
     * @param  Person  $person  The person.
     * @param  ListingChoices  $choices  Their choices.
     * @return ListingChoices|Refusal The choices as kept; a refusal with code `invalidArgument` naming, by its
     *                                place in `shownFields`, each field that is not offered in the
     *                                directory or that the person has no value of, and nothing changed;
     *                                `notFound` where the person was merged into another while the call
     *                                waited for the lock (MEM-14).
     */
    public function choose(Person $person, ListingChoices $choices): ListingChoices|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $choices): ListingChoices|Refusal {
            if (Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() === null) {
                return StandardRefusals::notFound();
            }
            $values = $this->offeredValues($person);
            $problems = [];
            foreach ($choices->shownFields as $index => $key) {
                if (! isset($values[$key])) {
                    $problems["shownFields.{$index}"] = 'This is not a field offered in the website directory that this person has a value of.';
                }
            }
            if ($problems !== []) {
                return StandardRefusals::invalidArgument($problems);
            }
            $listing = WebsiteDirectoryListing::query()->where('person_id', $person->id)->first() ?? new WebsiteDirectoryListing(['person_id' => $person->id]);
            $listing->fill(['listed' => $choices->listed, 'show_photo' => $choices->showPhoto, 'show_certifications' => $choices->showCertifications]);
            if (! $listing->exists || $listing->isDirty()) {
                $listing->save();
            }
            $chosen = array_map(static fn (string $key): int => $values[$key]->profile_field_id, $choices->shownFields);
            foreach (ProfileFieldValue::query()->where('person_id', $person->id)->orderBy('id')->get() as $value) {
                $value->shown_in_website_directory = in_array($value->profile_field_id, $chosen, true);
                if ($value->isDirty()) {
                    $value->save();
                }
            }

            return $this->choicesOf($person);
        });
    }

    /**
     * What the website directory shows now of each of some people: only those it shows at all.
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
        $listings = WebsiteDirectoryListing::query()->whereIn('person_id', $keys)->where('listed', true)->get()->keyBy('person_id');
        $listed = array_values(array_filter($people, static fn (Person $person): bool => $listings->has($person->id)));
        if ($listed === []) {
            return [];
        }
        $standings = $this->standings->getStatusesNow($listed);
        $listedKeys = array_map(static fn (Person $person): int => $person->id, $listed);
        $photos = $this->photos->given($listedKeys);
        $fields = $this->shownFieldsOf($listedKeys);
        $shown = [];
        foreach ($listed as $person) {
            $standing = $standings[$person->id] ?? null;
            $listing = $listings->get($person->id);
            if ($standing === null || ! $standing->isMember() || ! $listing instanceof WebsiteDirectoryListing || $this->ageReasonOf($person) !== null) {
                continue;
            }
            $photo = $listing->show_photo ? ($photos[$person->id] ?? null) : null;
            $shown[$person->id] = new ShownEntry(
                $person,
                $photo !== null,
                $fields[$person->id] ?? [],
                $photo === null ? null : $this->addresses->ofWebsiteDirectoryListing($person->publicId(), $photo->keptAt),
            );
        }

        return $shown;
    }

    /**
     * Why the person's age keeps them out of the website directory, whatever they chose: no date of birth on
     * record, or under 18 today in the organization's time zone (D231).
     *
     * @param  Person  $person  The person.
     * @return ?WebsiteDirectoryAgeReason Null where they are known to be 18 or older.
     */
    public function ageReasonOf(Person $person): ?WebsiteDirectoryAgeReason
    {
        if ($person->dateOfBirth() === null) {
            return WebsiteDirectoryAgeReason::NoDateOfBirth;
        }

        return $this->ages->isKnownAdult($person) ? null : WebsiteDirectoryAgeReason::Under18;
    }

    /**
     * One page of the people the website directory shows whose shown name or values hold every word, in name order.
     *
     * @param  list<string>  $words  The words, each found ignoring case; none for everyone shown.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ShownEntry>|Refusal A refusal with code `invalidArgument` for a cursor this search did not give.
     */
    public function search(array $words, PageRequest $page): Page|Refusal
    {
        $matches = [];
        foreach ($this->listed()->lazy(self::BATCH)->chunk(self::BATCH) as $batch) {
            /** @var list<Person> $people */
            $people = array_values($batch->all());
            foreach ($this->shownOf($people) as $entry) {
                if ($entry->matches($words)) {
                    $matches[] = $entry;
                }
            }
        }

        /** @var Page<ShownEntry>|Refusal */
        return $this->sections->page([$matches], $page);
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
            ->whereIn('id', WebsiteDirectoryListing::query()->select('person_id')->where('listed', true))
            ->orderBy('display_name')->orderBy('id');
    }

    /**
     * The keys of the fields offered in the website directory whose values a person chose to show, in key order.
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
     * A person's values of the fields offered in the website directory, by the fields' keys.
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
            if ($field->showsInWebsiteDirectory() && $value instanceof ProfileFieldValue) {
                $offered[$field->key] = $value;
            }
        }

        return $offered;
    }

    /**
     * The values each of some people chose to show, of the fields offered in the website directory now, in the
     * fields' key order.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, list<ShownField>> By the people's row keys.
     */
    private function shownFieldsOf(array $personKeys): array
    {
        $values = ProfileFieldValue::query()->whereIn('person_id', $personKeys)->where('shown_in_website_directory', true)->get();
        if ($values->isEmpty()) {
            return [];
        }
        $fields = ProfileField::query()->whereIn('id', $values->pluck('profile_field_id')->unique()->values()->all())->orderBy('key')->get();
        $shown = [];
        foreach ($fields as $field) {
            if (! $field->showsInWebsiteDirectory()) {
                continue;
            }
            foreach ($values as $value) {
                if ($value->profile_field_id === $field->id) {
                    $shown[$value->person_id][] = new ShownField($field->key, $field->name, $field->type, $value->value);
                }
            }
        }

        return $shown;
    }
}
