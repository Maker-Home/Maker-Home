<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\BuiltInHolder;
use App\ApiClient\CurrentToken;
use App\ApiClient\CurrentTokenInclude;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\UnexpectedAnswer;
use App\Services\SignIn\SignedInSession;
use App\Support\Api\OperationPermission;
use Psr\Log\LoggerInterface;

/**
 * Who is signed in, and what the API says they may do (docs/design.md R580, PRM-8, PRM-11): the one read
 * of who is calling, `readCurrentToken`, gives the person's id, name, sign-in address and whether they
 * have a picture, and the permission keys they hold, so a page's frame asks nothing else about the caller. The admin menu offers
 * a screen by these answers, and nothing here decides what a person may do: a screen still asks the API,
 * which refuses what the person may not.
 *
 * One instance serves one request, so the token is asked for once in a request and never kept past it
 * (SEC-62): a change of role shows on the next page. Nobody signed in, a refusal or an answer the client
 * cannot read is no person and no permissions; a refusal is told in the log.
 */
final class CurrentPerson
{
    /** Whether the token in use has been read in this request. */
    private bool $tokenRead = false;

    /** The token in use as the API answered it, once read; null for nobody signed in or an answer that cannot be read. */
    private CurrentToken|Refusal|null $token = null;

    /** @var list<\Closure(): void> What waits to be asked once the token has been read, in the order given. */
    private array $whenRead = [];

    /** Whether a refusal of the token has been told in the log in this request. */
    private bool $refusalTold = false;

    /** Whether the person's own record has been read in this request. */
    private bool $ownRead = false;

    /** The person's own record as the API answered it, once read; null where it could not be read. */
    private ?Person $own = null;

    /**
     * @param  ApiClient  $api  The API.
     * @param  SignedInSession  $session  Whether anyone is signed in.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     */
    public function __construct(
        private readonly ApiClient $api,
        private readonly SignedInSession $session,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * What the API holds about the token in use (`readCurrentToken`): whose it is and its sign-in session, with
     * what this frontend keeps about the person included (`appData`, docs/design.md API-27), so the frame's theme
     * and tours come with it in the one call.
     *
     * @return CurrentToken|Refusal|null Null when nobody is signed in or the answer cannot be read.
     */
    public function token(): CurrentToken|Refusal|null
    {
        if ($this->tokenRead) {
            return $this->token;
        }
        $this->tokenRead = true;
        if (! $this->session->isSignedIn()) {
            return null;
        }
        try {
            $this->token = $this->api->readCurrentToken(CurrentTokenInclude::AppData->value);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The token in use could not be read', ['reason' => $failure->getMessage()]);
        }
        $waiting = $this->whenRead;
        $this->whenRead = [];
        foreach ($waiting as $ask) {
            $ask();
        }

        return $this->token;
    }

    /**
     * Ask for something that needs who is calling as soon as the token has been read, and at once where it
     * has been (App\Http\Middleware\AskShellReads: the reads of the shell that need the person's id, which
     * then go in the page's first round). It is asked only where something reads the token, so a request
     * that never asks who is calling asks nothing for it.
     *
     * @param  \Closure(): void  $ask  What to ask; it adds reads to the request's pool and sends nothing.
     */
    public function whenRead(\Closure $ask): void
    {
        if ($this->tokenRead) {
            $ask();

            return;
        }
        $this->whenRead[] = $ask;
    }

    /**
     * The signed-in person's id.
     *
     * @return ?string Null when nobody is signed in or the API did not answer who.
     */
    public function id(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->person->id : null;
    }

    /**
     * The signed-in person's name, as the read of who is calling answers it.
     *
     * @return ?string Null when nobody is signed in or the API did not answer who.
     */
    public function name(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->person->name : null;
    }

    /**
     * The address the signed-in person signs in with, as the read of who is calling answers it.
     *
     * @return ?string Null when nobody is signed in, the API did not answer who, or they have none.
     */
    public function signInAddress(): ?string
    {
        $token = $this->token();

        return $token instanceof CurrentToken ? $token->signInAddress : null;
    }

    /**
     * What tells one picture of the signed-in person from another, for the address the account mark draws
     * it from: a short hash of who they are and when the picture on file was kept, as the read of who is
     * calling answers them, so a changed picture, or another person's, is a new address.
     *
     * @return ?string Null when nobody is signed in, the API did not answer who, or they have no picture.
     */
    public function photoVersion(): ?string
    {
        $token = $this->token();
        if (! $token instanceof CurrentToken || ! $token->hasPhoto || $token->photoKeptAt === null) {
            return null;
        }

        return substr(hash('sha256', $token->person->id.'|'.$token->photoKeptAt->format('Y-m-d\TH:i:s.uP')), 0, 16);
    }

    /**
     * The permission keys the person holds now, as the read of who is calling answers them.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        $token = $this->token();
        if ($token instanceof Refusal && ! $this->refusalTold) {
            $this->refusalTold = true;
            $this->log->info('The person\'s permissions could not be read, so no admin screen that needs one is offered', ['operation' => 'readCurrentToken', 'why' => $token->error->code]);
        }

        return $token instanceof CurrentToken ? $token->permissionsHeld : [];
    }

    /**
     * Whether the person holds a permission beyond what their standing gives: one the catalogue does not
     * mark as held in good standing, so one only a role gives (docs/design.md PRM-11, DIR-2). A member in
     * good standing who holds no role holds the website directory's search, and nothing that leads to the admin
     * pages.
     */
    public function holdsRolePermission(): bool
    {
        foreach ($this->permissions() as $held) {
            $permission = PermissionKey::tryFrom($held);
            if ($permission === null || ! $permission->heldInGoodStanding()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the person may make a call of the API on their own record: as {@see mayCall()}, or as the
     * record's own person, where the operation is built in for them (or for a member in good standing, and
     * they are one). A page of the person's own asks this, so a member is offered what the server would answer.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     */
    public function mayCallOnOwn(string $operationId): bool
    {
        return $this->mayCallAs($operationId, [Relationship::Own]);
    }

    /**
     * Whether the person may make a call of the API on a record they stand in these relationships to: as
     * {@see mayCall()}, or where the operation is built in for one of them (for each of its records, all
     * of those it names). The page works out the relationships from the record it has read (the person's
     * own id, the class's instructors, the membership's payer), and only what it read; the API still
     * refuses what the person may not do.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     * @param  list<Relationship>  $relationships  What the person is to the record.
     */
    public function mayCallAs(string $operationId, array $relationships): bool
    {
        if ($this->mayCall($operationId)) {
            return true;
        }
        if ($relationships === [] || ! OperationPermission::exists($operationId) || ! $this->token() instanceof CurrentToken) {
            return false;
        }
        $own = in_array(Relationship::Own, $relationships, true);
        foreach (OperationPermission::builtInFor($operationId) as $holder) {
            if (in_array($holder, $relationships, true) || ($own && $holder === BuiltInHolder::GoodStanding && $this->inGoodStanding())) {
                return true;
            }
        }
        $forEach = OperationPermission::builtInForEach($operationId);

        return $forEach !== [] && array_all($forEach, static fn (Relationship $each): bool => in_array($each, $relationships, true));
    }

    /**
     * Whether the person is known not to be allowed a call on a record they stand in these relationships to:
     * the token in use was read, and neither its permissions nor a relationship give the call
     * ({@see mayCallAs()}). Where the token could not be read, or the sign-in has ended, nothing is known, and
     * the answer is false: the press is sent, and the server answers it in its own words. A press asks this
     * before it sends anything (App\Services\Admin\FormOutcome::notPermitted()); the server still decides.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     * @param  list<Relationship>  $relationships  What the person is to the record, where the press knows it.
     */
    public function knownNotPermitted(string $operationId, array $relationships = []): bool
    {
        return $this->token() instanceof CurrentToken && ! $this->mayCallAs($operationId, $relationships);
    }

    /**
     * Whether the person may make a call of the API, on any record: whether the operation is public, or they
     * hold the permission it asks, or it is built in for anyone signed in, or, built in alone for members in
     * good standing, they are one, as the generated client carries it ({@see OperationPermission}). What a
     * relationship to one record gives is not known here ({@see mayCallAs()}). An operation the client does
     * not have is refused and told in the log. A control and a read a page makes only when it is allowed ask
     * this, by the operation's id, so neither is enabled by a permission other than its call's; the API still
     * refuses what the person may not do.
     *
     * @param  string  $operationId  The operation's id, as the client names its method.
     */
    public function mayCall(string $operationId): bool
    {
        if (! OperationPermission::exists($operationId)) {
            $this->log->warning('A page asked about an operation the API does not have, so its control is drawn disabled', ['operation' => $operationId]);

            return false;
        }
        if (OperationPermission::isPublic($operationId)) {
            return true;
        }
        $permission = OperationPermission::of($operationId);
        if ($permission !== OperationPermission::NONE && in_array($permission, $this->permissions(), true)) {
            return true;
        }
        $holders = OperationPermission::builtInFor($operationId);
        if (! $this->token() instanceof CurrentToken) {
            return false;
        }

        return in_array(BuiltInHolder::SignedIn, $holders, true)
            || ($permission === OperationPermission::NONE && $holders === [BuiltInHolder::GoodStanding] && $this->inGoodStanding());
    }

    /**
     * Whether the person may open another person's page (`readPerson`): as {@see mayCall()}, or by what
     * they are to that person ({@see relationshipsTo()}). A list's link to a person asks this, so a
     * guardian, a household's payer or one of its adults is offered the page the server answers them.
     *
     * @param  string  $personId  The person the link leads to.
     */
    public function mayOpenPerson(string $personId): bool
    {
        return $this->mayCall('readPerson') || $this->mayCallAs('readPerson', $this->relationshipsTo($personId));
    }

    /**
     * Whether the person may open another person's page, as far as is known with no read: it is their own,
     * or they may read people ({@see mayCall()}). What a relationship gives needs their own record
     * ({@see mayOpenPerson()}), so a name drawn by <x-person-link> on a page that reads no such record is
     * plain text for a guardian or a household's people.
     *
     * @param  string  $personId  The person the link leads to.
     */
    public function mayOpenPersonUnread(string $personId): bool
    {
        return $personId === $this->id() || $this->mayCall('readPerson');
    }

    /**
     * What the signed-in person is to another person known only by id, as the server works it out
     * (docs/design.md PRM-15): the person themselves; the guardian of a child under 18; the payer of
     * their household; or one of its other people, an adult of it only where a recorded date of birth
     * says they are 18 or more. All but the first are read from the person's own record, once in a
     * request and only when asked.
     *
     * @param  string  $personId  The other person's id.
     * @return list<Relationship>
     */
    public function relationshipsTo(string $personId): array
    {
        $id = $this->id();
        if ($id === null) {
            return [];
        }
        if ($personId === $id) {
            return [Relationship::Own];
        }
        $own = $this->ownRecord();
        if ($own === null) {
            return [];
        }
        $named = static fn (array $people): bool => array_any($people, static fn (Reference $other): bool => $other->id === $personId);
        $relationships = [];
        $household = $own->household;
        if ($household !== null && $named($household->people)) {
            $relationships[] = $this->householdRelationship($household->payer->id);
        }
        if ($named($own->guardianOf ?? [])) {
            $relationships[] = Relationship::Guardian;
        }

        return $relationships;
    }

    /**
     * What the signed-in person is to another person of a household they share: its payer, else an adult
     * of it where a recorded date of birth says they are 18 or more, else one under 18, as the server
     * counts them (a person whose date of birth is not on record is not known to be an adult).
     *
     * @param  string  $payerId  The household's payer's id.
     */
    public function householdRelationship(string $payerId): Relationship
    {
        if ($payerId === $this->id()) {
            return Relationship::Payer;
        }
        $own = $this->ownRecord();

        return $own !== null && $own->dateOfBirth !== null && $own->under18 === false ? Relationship::HouseholdAdult : Relationship::HouseholdUnder18;
    }

    /**
     * The signed-in person's own record (`readPerson`), read once in a request and only when a
     * relationship needs it.
     *
     * @return ?Person Null where nobody is signed in, or the API refused or could not be read.
     */
    private function ownRecord(): ?Person
    {
        if ($this->ownRead) {
            return $this->own;
        }
        $this->ownRead = true;
        $id = $this->id();
        if ($id === null) {
            return null;
        }
        try {
            $read = $this->api->readPerson($id);
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The signed-in person\'s own record could not be read', ['reason' => $failure->getMessage()]);

            return null;
        }
        $this->own = $read instanceof Person ? $read : null;

        return $this->own;
    }

    /**
     * Whether the person is a member in good standing or in grace now, as the read of who is calling answers it.
     */
    private function inGoodStanding(): bool
    {
        $token = $this->token();

        return $token instanceof CurrentToken && $token->member;
    }

    /**
     * Whether the person may make what a read or a control asks: a call of the API, by the operation's id
     * ({@see mayCall()}), or, where the operation's own code asks a second permission that no operation asks
     * as its own (`x-alsoAsks`), that permission, named as data and held as the read of who is calling lists it.
     *
     * @param  PermissionKey|string  $operationOrPermission  The operation's id, or the permission.
     */
    public function allows(PermissionKey|string $operationOrPermission): bool
    {
        return $operationOrPermission instanceof PermissionKey
            ? in_array($operationOrPermission->value, $this->permissions(), true)
            : $this->mayCall($operationOrPermission);
    }
}
