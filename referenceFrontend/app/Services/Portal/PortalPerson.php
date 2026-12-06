<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerBalance;
use App\ApiClient\Membership;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonReference;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Portal\PortalRefusals;
use Psr\Log\LoggerInterface;

/**
 * The signed-in person as the portal reads them (docs/design.md section 12): who they are from the token
 * in use ({@see CurrentPerson}), their own record as `readPerson` answers it, with the fields their
 * relationship to it lets them see, with their memberships not ended and what they owe and have in
 * credit, which that record carries, and whether they are current in each agreement as
 * `listPersonAgreements` answers it. A page that draws a list of the person's beside the record, such as the
 * agreements or the recurring items, says so before it asks for the record ({@see self::draws()}), and the
 * record is then read with them included, in one call ({@see self::included()}).
 *
 * One instance serves one request, so each answer is asked for once in a request and never kept past it.
 * Nobody signed in is null; a refusal is the API's; an answer the client cannot read is told in the log
 * and answered as `unexpected`. A page that reads several things at once asks for the record with them
 * ({@see self::ask()}), and the record is then read from that call.
 */
final class PortalPerson implements PooledReader
{
    /** How many agreements are read: one page, which holds every agreement the organization asks people to sign. */
    public const int AGREEMENTS_READ = 50;

    /** Whether the person's record has been asked for in this request. */
    private bool $recordRead = false;

    /** The record, once read. */
    private Person|Refusal|null $record = null;

    /** Whether the person's agreements have been asked for in this request. */
    private bool $agreementsRead = false;

    /** The agreements, once read. */
    private PersonAgreementList|Refusal|null $agreements = null;

    /** @var list<PersonInclude> The lists the page draws beside the record, so the record is read with them. */
    private array $draws = [];

    /** @var ?PendingCall<Person> readPerson added to the request's pool; null where it was not. */
    private ?PendingCall $pending = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $current  Who the token in use belongs to.
     * @param  SignedInSession  $session  Whether anyone is signed in.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     * @param  ?ApiPool  $pool  The request's reads sent together; null for one made by hand, which reads alone.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly CurrentPerson $current,
        private readonly SignedInSession $session,
        private readonly LoggerInterface $log,
        private readonly ?ApiPool $pool = null,
    ) {}

    /**
     * Ask for the person's own record in the request's pool, once, where it has not been read and the read
     * of who is calling names the person; with the lists included that the page said it draws
     * ({@see self::draws()}), which it says first.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->recordRead || $this->pending !== null || $this->pool === null) {
            return;
        }
        $token = $this->token();
        if ($token instanceof CurrentToken) {
            $this->pending = $this->pool->readPerson($token->person->id, $this->includes());
        }
    }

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
     * Say that the page draws some of the person's lists beside the record, before the record is first asked
     * for: the record is then read with them included, in one call, and {@see self::included()} answers each
     * from it; {@see self::agreements()} answers the agreements so.
     *
     * @param  PersonInclude  ...$includes  The lists.
     */
    public function draws(PersonInclude ...$includes): void
    {
        foreach ($includes as $include) {
            if (! in_array($include, $this->draws, true)) {
                $this->draws[] = $include;
            }
        }
    }

    /**
     * The includes the record is read with, by name with a comma between, in the order the API declares
     * them; null for none.
     */
    private function includes(): ?string
    {
        $named = array_values(array_filter(PersonInclude::cases(), fn (PersonInclude $include): bool => in_array($include, $this->draws, true)));

        return $named === [] ? null : implode(',', array_map(static fn (PersonInclude $include): string => $include->value, $named));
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
            $this->record = $this->pending !== null ? $this->pending->answer() : $this->api->readPerson($token->person->id, $this->includes());
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s own record could not be read', ['reason' => $failure->getMessage()]);
            $this->record = PortalRefusals::unreadable();
        }

        return $this->record;
    }

    /**
     * The person's memberships and their household's that have not ended, the newest first, as their own
     * record carries them.
     *
     * @return list<Membership>|Refusal|null Null when nobody is signed in; none where the record names none.
     */
    public function memberships(): array|Refusal|null
    {
        $record = $this->record();

        return $record instanceof Person ? ($record->memberships ?? []) : $record;
    }

    /**
     * What the person owes, what of it is overdue and what they have in credit (PRM-15), as their own
     * record carries it.
     *
     * @return LedgerBalance|Refusal|null Null when nobody is signed in, or the record carries none.
     */
    public function balance(): LedgerBalance|Refusal|null
    {
        $record = $this->record();

        return $record instanceof Person ? $record->balance : $record;
    }

    /**
     * Each agreement and whether the person is current in it now: from the record where the page draws
     * them beside it, and `unexpected` where they were offered there and not given; otherwise from the
     * list of the person's agreements.
     *
     * @return PersonAgreementList|Refusal|null Null when nobody is signed in.
     */
    public function agreements(): PersonAgreementList|Refusal|null
    {
        if ($this->agreementsRead) {
            return $this->agreements;
        }
        $this->agreementsRead = true;
        $record = in_array(PersonInclude::Agreements, $this->draws, true) ? $this->record() : null;
        if ($record instanceof Person && $record->included?->agreements !== null) {
            $this->agreements = $record->included->agreements;

            return $this->agreements;
        }
        if ($record instanceof Person && self::offered($record, PersonInclude::Agreements)) {
            // It may be given and was not: the server could not read it just now.
            $this->agreements = PortalRefusals::unreadable();

            return $this->agreements;
        }
        $token = $this->token();
        if (! $token instanceof CurrentToken) {
            $this->agreements = $token;

            return $this->agreements;
        }
        try {
            $this->agreements = $this->api->listPersonAgreements($token->person->id, null, self::AGREEMENTS_READ);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s agreements could not be read', ['reason' => $failure->getMessage()]);
            $this->agreements = PortalRefusals::unreadable();
        }

        return $this->agreements;
    }

    /**
     * One of the person's lists as the record gave it, where the page draws it beside the record
     * ({@see self::draws()}): its first page, or `unexpected` where it was offered and not given; null where the
     * page does not draw it beside the record, nobody is signed in, the record was refused, or it was not
     * offered, so the person may not be given it.
     *
     * @template T of object
     *
     * @param  PersonInclude  $include  The list.
     * @param  class-string<T>  $type  The answer of its list, which the include is.
     * @return T|Refusal|null
     */
    public function included(PersonInclude $include, string $type): ?object
    {
        $record = in_array($include, $this->draws, true) ? $this->record() : null;
        if (! $record instanceof Person) {
            return null;
        }
        $given = $record->included === null ? null : (get_object_vars($record->included)[$include->value] ?? null);
        if ($given instanceof $type) {
            return $given;
        }

        // It may be given and was not: the server could not read it just now.
        return self::offered($record, $include) ? PortalRefusals::unreadable() : null;
    }

    /**
     * Whether a record's read offered an include.
     *
     * @param  Person  $record  The record, as read.
     * @param  PersonInclude  $include  The include.
     */
    private static function offered(Person $record, PersonInclude $include): bool
    {
        foreach ($record->includable ?? [] as $offered) {
            if ($offered === $include || $offered === $include->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * The children the person is a guardian of, as their own record names them (PRM-15, W-87).
     *
     * @return list<PersonReference> None when the record names none, or could not be read.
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
