<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\CertificationState;
use App\ApiClient\FileAnswer;
use App\ApiClient\ImportRun;
use App\ApiClient\MembershipList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonRequirementList;
use App\ApiClient\Program;
use App\ApiClient\RecurringItemList;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationState;
use App\ApiClient\RoleGrant;
use App\ApiClient\SignInSessionList;
use App\Contracts\PooledReader;
use App\Services\Admin\AskedPowers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PersonPowers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;
use Illuminate\Http\Request;

/**
 * The reads of the cards of the Overview of a person's page ({@see ShowPerson}). The extra items the
 * person holds and the first pages of where they are signed in and of their personal tokens come with the
 * person, as includes the reader names when the page opens ({@see self::open()}); the Billing section draws
 * the same items ({@see recurringItems()}). The rest are asked together once the person is read
 * ({@see PersonPageRecord}), each only where the caller may make it and the record says there is something
 * to read: every membership ever held, where the address asks for it; their photo and their private photo;
 * a later page of sign-ins or tokens, where the address asks for one; the roles and the certifications that
 * say what they can do; and the run a refresh from the import source started, where the address names one.
 * What needs one of these answers is read as the card is drawn: the words of a limited token's choices,
 * and the catalogue the powers are counted in.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonOverviewReader implements PooledReader
{
    /** The cursor of the page of every membership ever held; null for the first. */
    private ?string $membershipsCursor = null;

    /** Whether the address asks for every membership, ended ones among them. */
    private bool $allMemberships = false;

    /** The cursor of the page of sign-in sessions; null for the first. */
    private ?string $sessionsCursor = null;

    /** The cursor of the page of personal tokens; null for the first. */
    private ?string $tokensCursor = null;

    /** The run a refresh from the import source started, as the address names it; null for none. */
    private ?string $refreshRunId = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<MembershipList> Every membership ever held; null where none was asked. */
    private ?PendingCall $memberships = null;

    /** @var ?PendingCall<FileAnswer> The person's photo; null where none was asked. */
    private ?PendingCall $photo = null;

    /** Whether the photo's card is drawn: where the read gave the person's contact details. */
    private bool $photoShown = false;

    /** @var ?PendingCall<FileAnswer> The person's private photo; null where none was asked. */
    private ?PendingCall $privatePhoto = null;

    /** Whether the private photo's card is drawn: where the caller may read it. */
    private bool $privatePhotoShown = false;

    /** The later pages of sign-in sessions and personal tokens; null where the card is not drawn. */
    private ?AskedSignIns $askedSignIns = null;

    /** The roles and certifications of the card Roles; null where the record carries no roles. */
    private ?AskedPowers $askedPowers = null;

    /** @var ?PendingCall<ImportRun> The run a refresh started; null where none was asked. */
    private ?PendingCall $refreshRun = null;

    /** What entering requires, as the person's read gave it under its include `requirements`, the first page of the onboarding tool's list, which names the certifications on every page; null where it did not. */
    private ?PersonRequirementList $includedEntering = null;

    /** @var array<string, PendingCall<Program>> The program of each coming registration, by the program's id. */
    private array $comingPrograms = [];

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonSignIns  $signIns  The Sign-ins and tokens card.
     * @param  PersonPowers  $powers  The card Roles.
     * @param  PersonPictures  $pictures  The person's photo and private photo.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly PersonSignIns $signIns,
        private readonly PersonPowers $powers,
        private readonly PersonPictures $pictures,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take what the page's address asks, forgetting what was asked before, and name the includes the
     * cards draw: the extra items, and the first page of sign-ins and of tokens where the address asks for
     * no later one and the caller may end the person's sign-ins.
     *
     * @param  string  $personId  The person, from the page's path.
     */
    public function open(Request $request, string $personId): void
    {
        $this->membershipsCursor = FormInput::query($request, ShowPerson::MEMBERSHIPS_CURSOR);
        $this->allMemberships = FormInput::query($request, array_key_first(ShowPerson::ALL_MEMBERSHIPS)) === ShowPerson::ALL_MEMBERSHIPS['memberships'] || $this->membershipsCursor !== null;
        $this->sessionsCursor = FormInput::query($request, PersonSignIns::SESSIONS_CURSOR);
        $this->tokensCursor = FormInput::query($request, PersonSignIns::TOKENS_CURSOR);
        $this->refreshRunId = FormInput::query($request, ShowPerson::REFRESH_RUN);
        $this->asked = false;
        $this->memberships = $this->photo = $this->privatePhoto = $this->refreshRun = null;
        $this->comingPrograms = [];
        $this->photoShown = $this->privatePhotoShown = false;
        $this->askedSignIns = null;
        $this->askedPowers = null;
        $this->includedEntering = null;
        $this->record->include(PersonInclude::RecurringItems);
        if ($this->access->mayCall('listPersonRequirements')) {
            $this->record->include(PersonInclude::Requirements);
        }
        if (PersonSignIns::revocableBy($this->access, $personId)) {
            $this->record->include(...array_merge(
                $this->sessionsCursor === null ? [PersonInclude::SignInSessions] : [],
                $this->tokensCursor === null ? [PersonInclude::PersonalTokens] : [],
            ));
        }
    }

    /**
     * Ask, once, for every read of the Overview that needs only the person, where the person was read.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        $relationships = Relationships::toPerson($person, $this->access);
        if ($this->allMemberships && $this->access->mayCallAs('listPersonMemberships', $relationships)) {
            $this->memberships = $this->pool->listPersonMemberships($person->id, $this->membershipsCursor, returnTotalSize: true);
        }
        $this->photoShown = $person->contactPoints !== null;
        $this->photo = $this->photoShown ? $this->pictures->askPhoto($person) : null;
        $this->privatePhotoShown = $this->access->mayCallAs('readPersonPrivatePhoto', $relationships);
        $this->privatePhoto = $this->privatePhotoShown ? $this->pictures->askPrivatePhoto($person) : null;
        if ($person->secondFactorSetUp !== null && PersonSignIns::revocableBy($this->access, $person->id)) {
            $this->askedSignIns = $this->signIns->ask($this->record, $person->id, $this->sessionsCursor, $this->tokensCursor);
        }
        if ($person->roles !== null) {
            $this->askedPowers = $this->powers->ask($person->roles, $person->included?->certificationHoldings);
        }
        if ($this->refreshRunId !== null && $this->access->mayCall('readPersonImportRefresh')) {
            $this->refreshRun = $this->pool->readPersonImportRefresh($person->id, $this->refreshRunId);
        }
        if ($person->included?->certificationHoldings !== null && $this->access->mayCall('listPersonRequirements')) {
            // What entering requires comes with the person, as its include; where the read holds it back, the
            // line is left out, as a refused read of it leaves it out.
            $this->includedEntering = $person->included->requirements;
            // readProgram is public; what this card draws of a program is read for a holder of what readProgramNeighbors asks, the permission to read every program.
            if ($this->access->mayCall('readProgramNeighbors')) {
                foreach (self::coming($person) as $registration) {
                    $programId = $registration->program?->id;
                    if ($programId !== null && ! isset($this->comingPrograms[$programId])) {
                        $this->comingPrograms[$programId] = $this->pool->readProgram($programId);
                    }
                }
            }
        }
    }

    /**
     * Where the person stands with the orientation, the certifications entering requires, for the Getting
     * started card (ADM-2, MEM-22): `completed` where they hold each of them, current or due for renewal;
     * `registered` where a coming registration of theirs is for a class of a program that grants one, with
     * the class and when it starts; `none` otherwise. Null where the line is left out: what entering requires
     * was not read or was refused, the person's certifications were not given, or entering requires none.
     *
     * @return ?array{state: 'completed'|'registered'|'none', session: ?string, startsAt: ?\DateTimeImmutable}
     */
    public function orientation(): ?array
    {
        $this->ask();
        $person = $this->record->person();
        $entering = $this->includedEntering;
        if (! $person instanceof Person || ! $entering instanceof PersonRequirementList || $entering->certifications === [] || $person->included?->certificationHoldings === null) {
            return null;
        }
        $held = [];
        foreach ($person->included->certificationHoldings->items as $holding) {
            $state = $holding->state instanceof CertificationState ? $holding->state : CertificationState::tryFrom($holding->state);
            if ($state === CertificationState::Current || $state === CertificationState::DueForRenewal) {
                $held[$holding->certification->id] = true;
            }
        }
        $required = array_map(static fn (Reference $certification): string => $certification->id, $entering->certifications);
        if (array_diff($required, array_keys($held)) === []) {
            return ['state' => 'completed', 'session' => null, 'startsAt' => null];
        }
        foreach (array_reverse(self::coming($person)) as $registration) {
            $asked = $registration->program === null ? null : ($this->comingPrograms[$registration->program->id] ?? null);
            $program = $asked?->answer();
            $grants = $program instanceof Program ? array_map(static fn (Reference $certification): string => $certification->id, $program->grantedCertifications ?? []) : [];
            if (array_intersect($grants, $required) !== []) {
                return ['state' => 'registered', 'session' => $registration->session->name, 'startsAt' => $registration->sessionStartsAt];
            }
        }

        return ['state' => 'none', 'session' => null, 'startsAt' => null];
    }

    /**
     * The person's registrations, as their read included them, that are not canceled and whose class is still
     * to start, for a class of a program; the newest made first.
     *
     * @param  Person  $person  The person.
     * @return list<Registration>
     */
    private static function coming(Person $person): array
    {
        $now = new \DateTimeImmutable;

        return array_values(array_filter($person->included?->registrations->items ?? [], static fn (Registration $registration): bool => $registration->program !== null
            && $registration->sessionStartsAt > $now
            && ($registration->state instanceof RegistrationState ? $registration->state : RegistrationState::tryFrom($registration->state)) !== RegistrationState::Canceled));
    }

    /**
     * The extra items the person holds as the read included them, for the Overview's Items card and the
     * Billing section alike, or why they were not given; null where the caller may not be given them.
     */
    public function recurringItems(): RecurringItemList|ShownRefusal|null
    {
        $person = $this->record->person();

        return $this->record->listed(PersonInclude::RecurringItems, $person instanceof Person ? $person->included?->recurringItems : null, null, 'readPerson');
    }

    /**
     * Whether the address asks for every membership, ended ones among them.
     */
    public function allMemberships(): bool
    {
        return $this->allMemberships;
    }

    /**
     * What the Overview's cards draw from these reads, by the names its view takes: each read's answer, or
     * its refusal fit to show; null where the card is not drawn.
     *
     * @return array{memberships: MembershipList|ShownRefusal|null, recurringItems: RecurringItemList|ShownRefusal|null, personPhoto: string|false|ShownRefusal|null, privatePhoto: string|false|ShownRefusal|null, signIns: ?array{sessions: SignInSessionList|ShownRefusal, tokens: PersonalTokenList|ShownRefusal, choices: TokenChoiceWords}, powers: ?list<array{title: string, given: ?RoleGrant, powers: string, lastUsedAt: ?\DateTimeImmutable}>, refreshRun: ImportRun|ShownRefusal|null, orientation: ?array{state: 'completed'|'registered'|'none', session: ?string, startsAt: ?\DateTimeImmutable}}
     */
    public function shown(): array
    {
        $this->ask();

        return [
            'memberships' => $this->part($this->memberships, 'listPersonMemberships'),
            'recurringItems' => $this->recurringItems(),
            'personPhoto' => $this->photoShown ? $this->pictures->shown($this->photo, 'readPersonPhoto') : null,
            'privatePhoto' => $this->privatePhotoShown ? $this->pictures->shown($this->privatePhoto, 'readPersonPrivatePhoto') : null,
            'signIns' => $this->askedSignIns === null ? null : $this->signIns->drawn($this->record, $this->askedSignIns, $this->access->id()),
            'powers' => $this->askedPowers === null ? null : $this->powers->drawn($this->askedPowers),
            'refreshRun' => $this->part($this->refreshRun, 'readPersonImportRefresh'),
            'orientation' => $this->orientation(),
        ];
    }

    /**
     * One part of the page as the API answered it: the answer, or its refusal fit to show; null where it
     * was not asked.
     *
     * @template T of object
     *
     * @param  ?PendingCall<T>  $asked  The read.
     * @param  string  $operation  The operation, for the log.
     * @return T|ShownRefusal|null
     */
    private function part(?PendingCall $asked, string $operation): ?object
    {
        $result = $asked?->answer();

        return $result instanceof Refusal ? $this->refusals->forPerson($result, $operation) : $result;
    }
}
