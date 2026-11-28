<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\FileAnswer;
use App\ApiClient\GivenRole;
use App\ApiClient\ImportRun;
use App\ApiClient\MembershipList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonalTokenList;
use App\ApiClient\RecurringItemList;
use App\ApiClient\Refusal;
use App\ApiClient\SignInSessionList;
use App\Contracts\PooledReader;
use App\Services\Admin\AskedPowers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PersonPowers;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalRecurring;
use App\Support\Admin\FormInput;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use App\Support\SignIn\TokenChoiceWords;
use Illuminate\Http\Request;

/**
 * The reads of the cards of the Overview of a person's page ({@see ShowPerson}), asked together once the
 * person is read ({@see PersonPageRecord}), each only where the caller may make it and the record says
 * there is something to read: every membership ever held, where the address asks for it; the extra items
 * the person holds; their photo and their private photo; a page of where they are signed in and of their
 * personal tokens; the roles and the certifications that say what they can do; and the run a refresh from
 * the import source started, where the address names one. The page of personal tokens is asked in the
 * page's next round ({@see askAfterSessions()}), once the sessions say the caller is shown the person's
 * sign-in. What needs one of these answers is read as the card is drawn: the words of a limited token's
 * choices, and the catalogue the powers are counted in. The extra items are read once for the page, as
 * many as the Billing section shows ({@see PortalRecurring::LIST_LIMIT}), and that section is given the
 * same read ({@see recurringItems()}).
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

    /** @var ?PendingCall<MembershipList> Every membership ever held; null where it was not asked. */
    private ?PendingCall $memberships = null;

    /** @var ?PendingCall<RecurringItemList> The extra items held; null where it was not asked. */
    private ?PendingCall $recurringItems = null;

    /** @var ?PendingCall<FileAnswer> The person's photo; null where it was not asked. */
    private ?PendingCall $photo = null;

    /** Whether the photo's card is drawn: where the read gave the person's contact details. */
    private bool $photoShown = false;

    /** @var ?PendingCall<FileAnswer> The person's private photo; null where it was not asked. */
    private ?PendingCall $privatePhoto = null;

    /** Whether the private photo's card is drawn: where the caller may read it. */
    private bool $privatePhotoShown = false;

    /** The sign-in sessions and personal tokens; null where they were not asked. */
    private ?AskedSignIns $askedSignIns = null;

    /** The roles and certifications of the card What they can do; null where the record carries no roles. */
    private ?AskedPowers $askedPowers = null;

    /** @var ?PendingCall<ImportRun> The run a refresh started; null where it was not asked. */
    private ?PendingCall $refreshRun = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonSignIns  $signIns  The Sign-ins and tokens card.
     * @param  PersonPowers  $powers  The card What they can do.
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
     * Take what the page's address asks, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->membershipsCursor = FormInput::query($request, ShowPerson::MEMBERSHIPS_CURSOR);
        $this->allMemberships = FormInput::query($request, array_key_first(ShowPerson::ALL_MEMBERSHIPS)) === ShowPerson::ALL_MEMBERSHIPS['memberships'] || $this->membershipsCursor !== null;
        $this->sessionsCursor = FormInput::query($request, PersonSignIns::SESSIONS_CURSOR);
        $this->tokensCursor = FormInput::query($request, PersonSignIns::TOKENS_CURSOR);
        $this->refreshRunId = FormInput::query($request, ShowPerson::REFRESH_RUN);
        $this->asked = false;
        $this->memberships = $this->recurringItems = $this->photo = $this->privatePhoto = $this->refreshRun = null;
        $this->photoShown = $this->privatePhotoShown = false;
        $this->askedSignIns = null;
        $this->askedPowers = null;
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
        if ($this->access->mayCallAs('listPersonRecurringItems', $relationships)) {
            $this->recurringItems = $this->pool->listPersonRecurringItems($person->id, null, PortalRecurring::LIST_LIMIT);
        }
        $this->photoShown = $person->contactPoints !== null;
        $this->photo = $this->photoShown ? $this->pictures->askPhoto($person) : null;
        $this->privatePhotoShown = $this->access->mayCallAs('readPersonPrivatePhoto', $relationships);
        $this->privatePhoto = $this->privatePhotoShown ? $this->pictures->askPrivatePhoto($person) : null;
        if ($person->secondFactorSetUp !== null && PersonSignIns::revocableBy($this->access, $person->id)) {
            $this->askedSignIns = $this->signIns->ask($person->id, $this->sessionsCursor, $this->tokensCursor);
        }
        if ($person->roles !== null) {
            $this->askedPowers = $this->powers->ask($person->roles, $person->included?->certificationHoldings);
        }
        if ($this->refreshRunId !== null && $this->access->mayCall('readPersonImportRefresh')) {
            $this->refreshRun = $this->pool->readPersonImportRefresh($person->id, $this->refreshRunId);
        }
    }

    /**
     * Add the read of the page of personal tokens to the request's pool, once the sessions are answered,
     * where they were asked and are shown ({@see PersonSignIns::askTokens()}).
     */
    public function askAfterSessions(): void
    {
        if ($this->askedSignIns !== null) {
            $this->askedSignIns = $this->signIns->askTokens($this->askedSignIns);
        }
    }

    /**
     * The read of the extra items the person holds, where the caller may make it, for the Billing section
     * to draw the same answer; null where it was not asked.
     *
     * @return ?PendingCall<RecurringItemList>
     */
    public function recurringItems(): ?PendingCall
    {
        return $this->recurringItems;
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
     * @return array{memberships: MembershipList|ShownRefusal|null, recurringItems: RecurringItemList|ShownRefusal|null, personPhoto: string|false|ShownRefusal|null, privatePhoto: string|false|ShownRefusal|null, signIns: ?array{sessions: SignInSessionList|ShownRefusal, tokens: PersonalTokenList|ShownRefusal, choices: TokenChoiceWords}, powers: ?list<array{title: string, given: ?GivenRole, powers: string, lastUsedAt: ?\DateTimeImmutable}>, refreshRun: ImportRun|ShownRefusal|null}
     */
    public function shown(): array
    {
        $this->ask();

        return [
            'memberships' => $this->part($this->memberships, 'listPersonMemberships'),
            'recurringItems' => $this->part($this->recurringItems, 'listPersonRecurringItems'),
            'personPhoto' => $this->photoShown ? $this->pictures->shown($this->photo, 'readPersonPhoto') : null,
            'privatePhoto' => $this->privatePhotoShown ? $this->pictures->shown($this->privatePhoto, 'readPersonPrivatePhoto') : null,
            'signIns' => $this->askedSignIns === null ? null : $this->signIns->drawn($this->askedSignIns, $this->access->id()),
            'powers' => $this->askedPowers === null ? null : $this->powers->drawn($this->askedPowers),
            'refreshRun' => $this->part($this->refreshRun, 'readPersonImportRefresh'),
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
        $answer = $asked?->answer();

        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation) : $answer;
    }
}
