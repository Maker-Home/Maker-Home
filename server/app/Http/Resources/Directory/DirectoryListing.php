<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\DirectoryAgeReason;
use App\Models\People\Person;
use App\Services\Directory\DirectoryListings;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Directory\ListingChoices;
use App\Support\Directory\ShownEntry;
use App\Support\PublicId;

/**
 * A person's choices for the member directory, and what it shows of them now (docs/design.md DIR-1,
 * DIR-4). The name shows whenever the listing does. A person whose age keeps them out of the directory
 * is told why, and keeps their choices for the day it no longer does (D231). Certifications are chosen
 * now and shown once a later phase records them.
 */
final readonly class DirectoryListing implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  The person.
     * @param  bool  $listed  Whether they chose to be in the directory.
     * @param  bool  $showPhoto  Whether their photo shows.
     * @param  bool  $showCertifications  Whether their certifications show.
     * @param  list<string>  $shownFields  The keys of the fields whose values they chose to show, in key order: fields offered in the directory now that they have a value of.
     * @param  bool  $shown  Whether the directory shows them now: listed, and in good standing or grace.
     * @param  ?DirectoryAgeReason  $ageReason  Why their age keeps them out of the directory, whatever they chose; null where it does not.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public bool $listed,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public bool $showPhoto,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public bool $showCertifications,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public array $shownFields,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public bool $shown,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public ?DirectoryAgeReason $ageReason,
    ) {}

    /**
     * The answer for a person's choices.
     *
     * @param  Person  $person  The person.
     * @param  ListingChoices  $choices  Their choices.
     * @param  ?ShownEntry  $shown  What the directory shows of them now; null where it shows nothing.
     * @param  ?DirectoryAgeReason  $ageReason  Why their age keeps them out of it; null where it does not.
     */
    public static function of(Person $person, ListingChoices $choices, ?ShownEntry $shown, ?DirectoryAgeReason $ageReason): self
    {
        return new self($person->publicId(), $choices->listed, $choices->showPhoto, $choices->showCertifications, $choices->shownFields, $shown !== null, $ageReason);
    }

    /**
     * The answer for a person's listing as it stands now, as its read gives it.
     *
     * @param  Person  $person  The person.
     * @param  DirectoryListings  $directory  Reads their choices and what the directory shows of them.
     */
    public static function read(Person $person, DirectoryListings $directory): self
    {
        return self::of($person, $directory->choicesOf($person), $directory->shownOf([$person])[$person->id] ?? null, $directory->ageReasonOf($person));
    }

    /**
     * The person whose choices these are.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
