<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\SignInAddressResult;
use App\Models\Documents\Document;
use App\Models\Files\StoredFile;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Agreements\AgreementDocuments;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\People\PersonListing;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Services\People\ProfileFields;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\NewMembership;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\People\NewPerson;
use App\Support\People\PersonFilter;
use App\Support\People\ProfileFieldValueToSet;
use App\Support\Refusal;
use App\Support\SignInPages\SampleAdmin;
use App\Support\WebsiteDirectory\ListingChoices;
use Carbon\CarbonImmutable;
use Database\Fixtures\SampleAdminFixture;

/**
 * The sixth chapter of the sample set: the people of {@see SampleRoster}, each found by their email
 * address and made where they are not there, at their moment of the walk. A member is made as they join,
 * with their membership opened, given at no charge, or left pending; a payer with their household, its
 * young people tied to them as their guardian; a person who took a class just before it. As each is made
 * they sign the liability waiver, a guardian for a young person, and a member the member agreement, but
 * for six. Six sign in with the sample admin's password, five members hold a starting role, forty are in
 * the website directory with values of the organization's profile fields, ten of them with a photo, five have the
 * private photo the organization took in person and twenty changed a notification preference. Three members are
 * suspended part way through the walk. A person who is there already is left as they are, but for what an earlier load did not make.
 * At the end of each load it makes the second sample sign-in where they are not there yet, a member of
 * Regular Monthly who signed both agreements ({@see SampleAdminFixture::sampleMembership()}), so a
 * database that already holds the samples gains them by loading again.
 */
final readonly class PeopleSamples implements SampleChapter
{
    /** The word every sample address holds, which finds the people there already. */
    private const string ADDRESS_WORD = '.sample@';

    /**
     * @param  PersonRepository  $people  Makes the people.
     * @param  PersonListing  $listing  Finds the people there already.
     * @param  SignInAddressRepository  $signIns  Gives the six their sign-in addresses.
     * @param  Passwords  $passwords  Gives the six their password, and mends an earlier load's.
     * @param  HouseholdRepository  $households  The households.
     * @param  GuardianshipRepository  $guardianships  Ties guardians.
     * @param  SuspensionRepository  $suspensions  Suspends two members.
     * @param  MembershipRepository  $memberships  Opens and gives the memberships.
     * @param  RoleService  $roles  The starting roles.
     * @param  RoleGrantService  $grants  Gives them.
     * @param  WebsiteDirectoryListings  $websiteDirectory  The website directory.
     * @param  ProfileFields  $fields  The values of the profile fields.
     * @param  PersonPhotos  $photos  The photos.
     * @param  PersonPrivatePhotos  $privatePhotos  The private photos.
     * @param  NotificationCatalogue  $notices  The notifications a person chooses for.
     * @param  NotificationPreferenceRepository  $preferences  Their choices.
     * @param  AgreementDocuments  $agreements  The current version of each agreement.
     * @param  AgreementSignatures  $signatures  Records the signatures.
     * @param  SampleAdminFixture  $sampleAdmins  Makes the second sample sign-in.
     * @param  SignInAccounts  $accounts  Whether the second sample sign-in is there already.
     */
    public function __construct(
        private PersonRepository $people,
        private PersonListing $listing,
        private SignInAddressRepository $signIns,
        private Passwords $passwords,
        private HouseholdRepository $households,
        private GuardianshipRepository $guardianships,
        private SuspensionRepository $suspensions,
        private MembershipRepository $memberships,
        private RoleService $roles,
        private RoleGrantService $grants,
        private WebsiteDirectoryListings $websiteDirectory,
        private ProfileFields $fields,
        private PersonPhotos $photos,
        private PersonPrivatePhotos $privatePhotos,
        private NotificationCatalogue $notices,
        private NotificationPreferenceRepository $preferences,
        private AgreementDocuments $agreements,
        private AgreementSignatures $signatures,
        private SampleAdminFixture $sampleAdmins,
        private SignInAccounts $accounts,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'people';
    }

    /**
     * What the chapter holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'people';
    }

    /**
     * Find the people there already and the starting roles, and choose each new person's moment.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        $found = [];
        $people = AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->listing->page(new PersonFilter([self::ADDRESS_WORD], true), $page));
        foreach ($this->people->getEmailsByPerson($people) as $key => $point) {
            $found[strtolower($point->value)] = $key;
        }
        $byKey = [];
        foreach ($people as $person) {
            $byKey[$person->id] = $person;
        }
        foreach (SampleRoster::of($context->size) as $sample) {
            $key = $found[$sample->email()] ?? null;
            if ($key !== null) {
                $context->people[$sample->number] = $byKey[$key];
            } else {
                $context->newPeople[$sample->number] = true;
            }
        }
        foreach (AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->roles->page($page)) as $role) {
            if ($role->starting_key !== null) {
                $context->roles[$role->starting_key] = $role;
            }
        }
        $context->sessionsTaken = (new SampleSessions)->assign($context);

        return 0;
    }

    /**
     * Make each new person at their moment, and suspend the two.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        $actions = [];
        $roster = SampleRoster::of($context->size);
        foreach ($roster as $sample) {
            if (! isset($context->newPeople[$sample->number]) || ($sample->household !== null && ! $sample->payer)) {
                continue;
            }
            $household = array_values(array_filter($roster, static fn (SamplePerson $other): bool => $sample->payer && $other->household === $sample->household && ! $other->payer));
            $actions[] = new SampleAction($this->madeAt($context, $sample), $this->key(), fn (): int => $this->make($context, $sample, $household));
            if ($sample->suspended) {
                $at = max($context->at(0.7), $this->madeAt($context, $sample)->modify('+1 day'));
                $actions[] = new SampleAction($at > $context->now ? $context->now : $at, $this->key(), function () use ($context, $sample): int {
                    self::accepted($this->suspensions->suspend($context->people[$sample->number], SampleSetWords::REASONS['suspension'], ActedBy::person($context->admin())));

                    return 0;
                });
            }
        }

        return $actions;
    }

    /**
     * Mend what an earlier load left as the set does not make it now: a password, and a suspension. Make the
     * second sample sign-in where an earlier load did not.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $mended = 0;
        foreach (SampleRoster::of($context->size) as $sample) {
            $person = $context->people[$sample->number] ?? null;
            // A person an earlier load gave the sample admin's short password, which the rule for a member's
            // password does not let sign in now, is given the people's own once: the check is the hash's, and
            // a password a person chose since is theirs and left as it is.
            if ($sample->signsIn && $person !== null && ! isset($context->newPeople[$sample->number]) && $this->passwords->matches($person, SampleAdmin::PASSWORD)) {
                $this->givePassword($person);
                $mended++;
            }
            // A member the set suspends whom an earlier load, made before the set suspended them, never
            // suspended is suspended once; one an admin reinstated since is left as they are.
            if ($sample->suspended && $person !== null && ! isset($context->newPeople[$sample->number]) && $this->suspensions->getLastBeganAt($person) === null) {
                self::accepted($this->suspensions->suspend($person, SampleSetWords::REASONS['suspension'], ActedBy::person($context->admin())));
                $mended++;
            }
        }
        $plan = $context->plans['regularMonthly'] ?? null;
        if ($plan !== null) {
            $made = $this->accounts->byAddress(SampleAdmin::MEMBERSHIP_ADDRESS) === null;
            $agreements = array_values(array_filter([$context->agreements['liabilityWaiver'] ?? null, $context->agreements['memberAgreement'] ?? null]));
            $this->sampleAdmins->sampleMembership($plan, $agreements);
            $mended += $made ? 1 : 0;
        }

        return $mended;
    }

    /**
     * Give a sample person who signs in the people's own password, which the rule for a member's password
     * must take.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException When the rule refuses it.
     */
    private function givePassword(Person $person): void
    {
        $refusal = $this->passwords->refusalOf($person, SamplePerson::SIGN_IN_PASSWORD);
        if ($refusal !== null) {
            throw new \LogicException("The sample people's password is refused: {$refusal}");
        }
        $this->passwords->set($person, SamplePerson::SIGN_IN_PASSWORD);
    }

    /**
     * When a person is made: a minute before the class they took, or as they join.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     */
    private function madeAt(SampleContext $context, SamplePerson $sample): \DateTimeImmutable
    {
        $session = $context->sessionsTaken[$sample->number] ?? null;
        if ($session !== null && ! $sample->isCovered()) {
            return SampleSessions::invoicedAt($context, $session)->modify('-1 minute');
        }

        return $context->at($sample->joins);
    }

    /**
     * Make one person, and their household where they pay for one.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     * @param  list<SamplePerson>  $household  The others of their household; none for a person who pays for none.
     */
    private function make(SampleContext $context, SamplePerson $sample, array $household): int
    {
        $person = $this->person($context, $sample);
        $made = 1;
        $tied = null;
        if ($sample->household !== null) {
            $tied = self::accepted($this->households->create($person));
            $context->households[$sample->household] = $tied;
            foreach ($household as $other) {
                $member = $this->person($context, $other);
                $made++;
                if ($other->guardian !== null) {
                    self::accepted($this->guardianships->add($person, $member));
                }
                self::accepted($this->households->add($tied, $member));
            }
        }
        if ($sample->guardian !== null && isset($context->people[$sample->guardian])) {
            self::accepted($this->guardianships->add($context->people[$sample->guardian], $person));
        }
        $this->membership($context, $sample, $person, $tied);
        foreach ([$sample, ...$household] as $signer) {
            $this->sign($context, $signer);
        }

        return $made;
    }

    /**
     * Make one person, with what they hold of their own.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     */
    private function person(SampleContext $context, SamplePerson $sample): Person
    {
        $born = CarbonImmutable::parse($context->today(), $context->zone)->subYearsNoOverflow($sample->age)->subDays(($sample->number * 11) % 300);
        $person = $this->people->create(new NewPerson(legalName: $sample->name(), dateOfBirth: $born->toDateTimeImmutable(), email: $sample->email(), phone: $sample->phone(), displayName: $sample->displayName()));
        $context->people[$sample->number] = $person;
        if ($sample->signsIn) {
            if ($this->signIns->changeOwnAddress($person, $sample->email()) !== SignInAddressResult::Changed) {
                throw new \LogicException("The sample sign-in address of {$sample->name()} was not given.");
            }
            $this->givePassword($person);
        }
        if ($sample->role !== null && isset($context->roles[$sample->role])) {
            self::accepted($this->grants->grantRole($person, $context->roles[$sample->role], null, ActedBy::system()));
        }
        if ($sample->changesNotices) {
            $this->changeNotices($person);
        }
        if ($sample->listed) {
            $this->list($context, $sample, $person);
        }
        // Kept where a store of files is in use, as the photo a person gives is; left out where none is.
        if ($sample->privatePhoto) {
            $picture = new \SplTempFileObject;
            $picture->fwrite((string) base64_decode(SampleSetWords::PRIVATE_PHOTO_BASE64, true));
            $picture->rewind();
            $this->privatePhotos->put($person, $picture);
        }

        return $person;
    }

    /**
     * Open, give or leave pending the membership a person holds.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     * @param  Person  $person  Their record.
     * @param  ?Household  $household  Their household, where they pay for one.
     */
    private function membership(SampleContext $context, SamplePerson $sample, Person $person, ?Household $household): void
    {
        if ($sample->planKey === null || ! isset($context->plans[$sample->planKey])) {
            return;
        }
        $plan = $context->plans[$sample->planKey];
        $reasons = SampleSetWords::REASONS['assignment'];
        $membership = match ($sample->assignment) {
            SamplePerson::SPONSORED => $this->memberships->assign($person, $plan, $reasons[$sample->number % count($reasons)], null, ActedBy::person($context->admin())),
            SamplePerson::TO_BE_PAID => $this->memberships->assignToPay($person, $plan, ActedBy::person($context->admin())),
            default => $this->memberships->create(new NewMembership($person, $plan, household: $household)),
        };
        $context->memberships[$sample->number] = self::accepted($membership);
    }

    /**
     * A person's signatures: the liability waiver, a guardian's and their own for a young person, and the
     * member agreement for a member who signed it. A young person with no guardian on record signs nothing.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     */
    private function sign(SampleContext $context, SamplePerson $sample): void
    {
        $person = $context->people[$sample->number] ?? null;
        if ($person === null) {
            return;
        }
        $guardian = $sample->guardian !== null ? ($context->people[$sample->guardian] ?? null) : null;
        if ($sample->age < 18 && $guardian === null) {
            return;
        }
        $keys = ['liabilityWaiver'];
        if ($sample->isCovered() && $sample->signsMemberAgreement && $sample->age >= 18) {
            $keys[] = 'memberAgreement';
        }
        foreach ($keys as $key) {
            $agreement = $context->agreements[$key] ?? null;
            if ($agreement instanceof Document) {
                $this->signNow($agreement, $person, $guardian);
            }
        }
    }

    /**
     * Sign the current version of an agreement for oneself, or for a young person both as their guardian
     * and as themselves, so they read as signed (AGR-8).
     *
     * @param  Document  $agreement  The agreement.
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs beside a young person; null for an adult alone.
     */
    public function signNow(Document $agreement, Person $person, ?Person $guardian): void
    {
        $version = $this->agreements->currentVersions([$agreement])[$agreement->id];
        if ($guardian !== null) {
            self::accepted($this->signatures->recordSignature(new RecordSignatureRequest($version, $person, $guardian->display_name, AgreementSigningPlace::Joining, $guardian)));
        }
        self::accepted($this->signatures->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Joining)));
    }

    /**
     * Put a member in the website directory, with a value of each profile field in its type's form, each of
     * those offered there shown, and a photo where they have one.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The person.
     * @param  Person  $person  Their record.
     */
    private function list(SampleContext $context, SamplePerson $sample, Person $person): void
    {
        $values = [];
        foreach (SampleSetWords::PROFILE_FIELDS as $key => [, $type, , , $choices]) {
            $value = self::profileValue($context, $sample, $key, $type, $choices);
            if ($value !== null && $this->fields->find($key) !== null) {
                $values[] = new ProfileFieldValueToSet($key, $value);
            }
        }
        self::accepted($this->fields->set($person, $values, VisibilityClass::cases()));
        $photo = false;
        if ($sample->photo) {
            $picture = new \SplTempFileObject;
            $picture->fwrite((string) base64_decode(SampleSetWords::PHOTO_BASE64, true));
            $picture->rewind();
            $photo = $this->photos->put($person, $picture) instanceof StoredFile;
        }
        $shown = array_values(array_map(static fn (ProfileFieldValueToSet $value): string => $value->fieldKey, array_filter($values, static fn (ProfileFieldValueToSet $value): bool => SampleSetWords::PROFILE_FIELDS[$value->fieldKey][3] === true)));
        sort($shown);
        self::accepted($this->websiteDirectory->choose($person, new ListingChoices(true, $photo, false, $shown)));
    }

    /**
     * A sample member's value of one profile field, in its type's form, in turn by the member's number: one
     * or two interests, one way they heard of the space, a day some months before the samples' day, and the
     * values listed for the others; null for a field with none listed.
     *
     * @param  SampleContext  $context  The load.
     * @param  SamplePerson  $sample  The member.
     * @param  string  $key  The field's key.
     * @param  string  $type  The field's type.
     * @param  ?list<string>  $choices  The field's choices, for a type that has them.
     * @return string|int|float|bool|list<string>|null
     */
    private static function profileValue(SampleContext $context, SamplePerson $sample, string $key, string $type, ?array $choices): string|int|float|bool|array|null
    {
        $number = $sample->number;
        if ($type === 'date') {
            return CarbonImmutable::parse($context->today(), $context->zone)->subMonthsNoOverflow(2 + $number % 10)->toDateString();
        }
        if ($choices !== null) {
            $first = $choices[$number % count($choices)];

            return $type === 'choice' ? $first : ($number % 2 === 0 ? [$first, $choices[($number + 3) % count($choices)]] : [$first]);
        }
        $listed = SampleSetWords::PROFILE_VALUES[$key] ?? null;

        return $listed === null ? null : $listed[$number % count($listed)];
    }

    /**
     * Turn off one notification a person may turn off: the first such of the catalogue, by its key.
     *
     * @param  Person  $person  The person.
     */
    private function changeNotices(Person $person): void
    {
        $entries = array_values(array_filter($this->notices->all(), static fn (NotificationEntry $entry): bool => $entry->audience->isPersonal() && $entry->canBeTurnedOff));
        usort($entries, static fn (NotificationEntry $one, NotificationEntry $other): int => strcmp($one->key, $other->key));
        if ($entries !== []) {
            self::accepted($this->preferences->change($person, $entries[0], []));
        }
    }

    /**
     * What a service answered, where it did not refuse.
     *
     * @template TAnswer
     *
     * @param  TAnswer|Refusal  $result  The answer.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private static function accepted(mixed $result): mixed
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample person was refused: {$result->devMessage}");
        }

        return $result;
    }
}
