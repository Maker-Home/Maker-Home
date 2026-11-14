<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerBalance;
use App\ApiClient\MembershipList;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Portal\PortalRefusals;
use Psr\Log\LoggerInterface;

/**
 * The signed-in person as the portal reads them (docs/design.md section 12): who they are from the token
 * in use ({@see CurrentPerson}), their own record as `readPerson` answers it, with the fields their
 * relationship to it lets them see, their memberships as `listPersonMemberships` answers them, what they
 * owe and have in credit as `readPersonBalance` answers it, and whether they are current in each agreement
 * as `listPersonAgreements` answers it.
 *
 * One instance serves one request, so each answer is asked for once in a request and never kept past it.
 * Nobody signed in is null; a refusal is the API's; an answer the client cannot read is told in the log
 * and answered as `unexpected`.
 */
final class PortalPerson
{
    /** How many memberships are read: the newest page, which holds the one whose standing is told. */
    public const int MEMBERSHIPS_READ = 50;

    /** How many agreements are read: one page, which holds every agreement the organization asks people to sign. */
    public const int AGREEMENTS_READ = 50;

    /** Whether the person's record has been asked for in this request. */
    private bool $recordRead = false;

    /** The record, once read. */
    private Person|Refusal|null $record = null;

    /** Whether the memberships have been asked for in this request. */
    private bool $membershipsRead = false;

    /** The memberships, once read. */
    private MembershipList|Refusal|null $memberships = null;

    /** Whether the person's balance has been asked for in this request. */
    private bool $balanceRead = false;

    /** The balance, once read. */
    private LedgerBalance|Refusal|null $balance = null;

    /** Whether the person's agreements have been asked for in this request. */
    private bool $agreementsRead = false;

    /** The agreements, once read. */
    private PersonAgreementList|Refusal|null $agreements = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $current  Who the token in use belongs to.
     * @param  SignedInSession  $session  Whether anyone is signed in.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly CurrentPerson $current,
        private readonly SignedInSession $session,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * The token in use, as the API holds it.
     *
     * @return CurrentToken|Refusal|null Null when nobody is signed in; `unexpected` for an answer that
     *                                   cannot be read.
     */
    public function token(): CurrentToken|Refusal|null
    {
        $token = $this->current->token();
        if ($token === null && $this->session->isSignedIn()) {
            return PortalRefusals::unreadable();
        }

        return $token;
    }

    /**
     * The person's own record.
     *
     * @return Person|Refusal|null Null when nobody is signed in.
     */
    public function record(): Person|Refusal|null
    {
        if ($this->recordRead) {
            return $this->record;
        }
        $this->recordRead = true;
        $token = $this->token();
        if (! $token instanceof CurrentToken) {
            $this->record = $token;

            return $this->record;
        }
        try {
            $this->record = $this->api->readPerson($token->personId);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s own record could not be read', ['reason' => $failure->getMessage()]);
            $this->record = PortalRefusals::unreadable();
        }

        return $this->record;
    }

    /**
     * The person's memberships and their household's, the newest first.
     *
     * @return MembershipList|Refusal|null Null when nobody is signed in.
     */
    public function memberships(): MembershipList|Refusal|null
    {
        if ($this->membershipsRead) {
            return $this->memberships;
        }
        $this->membershipsRead = true;
        $token = $this->token();
        if (! $token instanceof CurrentToken) {
            $this->memberships = $token;

            return $this->memberships;
        }
        try {
            $this->memberships = $this->api->listPersonMemberships($token->personId, null, self::MEMBERSHIPS_READ);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s memberships could not be read', ['reason' => $failure->getMessage()]);
            $this->memberships = PortalRefusals::unreadable();
        }

        return $this->memberships;
    }

    /**
     * What the person owes, what of it is overdue and what they have in credit (PRM-15).
     *
     * @return LedgerBalance|Refusal|null Null when nobody is signed in.
     */
    public function balance(): LedgerBalance|Refusal|null
    {
        if ($this->balanceRead) {
            return $this->balance;
        }
        $this->balanceRead = true;
        $token = $this->token();
        if (! $token instanceof CurrentToken) {
            $this->balance = $token;

            return $this->balance;
        }
        try {
            $this->balance = $this->api->readPersonBalance($token->personId);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s balance could not be read', ['reason' => $failure->getMessage()]);
            $this->balance = PortalRefusals::unreadable();
        }

        return $this->balance;
    }

    /**
     * Each agreement and whether the person is current in it now.
     *
     * @return PersonAgreementList|Refusal|null Null when nobody is signed in.
     */
    public function agreements(): PersonAgreementList|Refusal|null
    {
        if ($this->agreementsRead) {
            return $this->agreements;
        }
        $this->agreementsRead = true;
        $token = $this->token();
        if (! $token instanceof CurrentToken) {
            $this->agreements = $token;

            return $this->agreements;
        }
        try {
            $this->agreements = $this->api->listPersonAgreements($token->personId, null, self::AGREEMENTS_READ);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s agreements could not be read', ['reason' => $failure->getMessage()]);
            $this->agreements = PortalRefusals::unreadable();
        }

        return $this->agreements;
    }

    /**
     * The children the person is a guardian of, as their own record names them (PRM-15, W-87).
     *
     * @return list<PersonSummary> None when the record names none, or could not be read.
     */
    public function children(): array
    {
        $record = $this->record();

        return $record instanceof Person ? ($record->guardianOf ?? []) : [];
    }

    /**
     * Whether a person is one of the signed-in person's children.
     *
     * @param  string  $personId  The person's id.
     */
    public function isGuardianOf(string $personId): bool
    {
        foreach ($this->children() as $child) {
            if ($child->id === $personId) {
                return true;
            }
        }

        return false;
    }
}
