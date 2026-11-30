<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Certifications\NewlyCertified;
use App\Contracts\HookAnnouncer;
use App\Contracts\Permissions\HoldingsCache;
use App\Contracts\Permissions\NeededByRoles;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\GrantMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RowsReach;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Certifications\CertificationStanding;
use App\Support\Certifications\HoldingRecord;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use App\Support\Requirements\JoinedRequirement;
use App\Support\Requirements\RequirementWords;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who holds each certification (docs/design.md CERT-4, CERT-6, CERT-7, CERT-9, CERT-13): the one place a
 * certification is granted to a person and revoked, and where holdings and their grants are found and
 * listed. Who may do so is the permission function's; each change is audited and announced.
 *
 * A person holds at most one holding of a certification that is not revoked. A grant to a person who holds
 * none starts a holding, whose period starts that day. One to a holder whose holding is due for renewal or
 * expired renews it: the new period starts the day after the old one ends, early or late, and a grant by
 * hand renews only a certification renewed by a new grant. One to a holder whose holding has lapsed gives a
 * period from that day. One to a holder still current, before renewal opens, is refused. Grants are only
 * ever added to. A revocation is recorded on the holding with who, when and why, and the next grant starts
 * a new holding. A grant takes the certification's row for update, and a revocation the holding's, so two
 * at once take turns.
 *
 * A certification is granted only to a person who meets every requirement of its joined list, its own and
 * those it takes from an area that marks it as required (CERT-15, ACC-30): every way of granting asks
 * {@see lackingRequirements()}, the one question of it, at a first grant and at a grant after a lapse or a
 * revocation, and a renewal asks nothing. The import of existing records does not ask it
 * ({@see grantFromImport()}). A grant by hand alone may be sent past what is unmet, by a caller
 * {@see RequirementOverrides} allows, and then records what was unmet as it stood.
 *
 * A certification that carries permissions is granted only as {@see CarriedPermissionGrants} allows
 * (PRM-7): every grant asks it before anything is written, with the certification read again under a
 * shared lock, so a set of what it carries and a grant take turns. A renewal of a holding that still
 * stands is asked only that nobody renews their own. An import grants no such certification, since no
 * person stands behind it.
 *
 * Nobody grants or renews for themselves a certification that a role they hold in date needs, nor a key for
 * its maker (PRM-7): the role stops while it does not count, and only another person who may grant it makes
 * it count again. Every grant asks it beside what a certification carries; the system's own act does not.
 */
final readonly class CertificationHoldings
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  MembershipDays  $days  The organization's today and the moment now.
     * @param  CertificationStandings  $standings  Where a holding stands.
     * @param  HookAnnouncer  $hooks  Announces a grant and a revocation.
     * @param  CertificationRequirements  $requirements  What each certification's joined list asks, and who does not meet it.
     * @param  NewlyCertified  $newlyCertified  What follows a person newly holding a certification: active for the course it certifies teachers of.
     * @param  KeyColumns  $keyColumns  Writes who granted or revoked, the integration key's column once it is there.
     * @param  HoldingsCache  $holdingsCache  Forgets what callers hold, after a grant, a renewal or a revocation, since a certification may carry permissions.
     * @param  CarriedPermissionGrants  $carried  Who may make a new holder of a certification that carries permissions.
     * @param  NeededByRoles  $neededBy  Which roles of the grantee need the certification, and announces a system admin's role kept working past a revocation of one it needs.
     * @param  ResponsiblePerson  $responsible  The person a grant is answerable to: the person, or a key's maker.
     * @param  RequirementOverrides  $overrides  Who may grant past the requirements a person does not meet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private CertificationStandings $standings,
        private HookAnnouncer $hooks,
        private CertificationRequirements $requirements,
        private NewlyCertified $newlyCertified,
        private KeyColumns $keyColumns,
        private HoldingsCache $holdingsCache,
        private CarriedPermissionGrants $carried,
        private NeededByRoles $neededBy,
        private ResponsiblePerson $responsible,
        private RequirementOverrides $overrides,
    ) {}

    /**
     * Grant a certification to a person: a first grant, a renewal, or a grant after a lapse. The caller
     * has its actor set.
     *
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What, not deleted, taken for update in the caller's transaction.
     * @param  GrantMethod  $method  How.
     * @param  ActedBy  $by  Who grants it: a person, an integration key, or the system where nobody on record does.
     * @param  ?string  $note  What they wrote, 1 to 500 characters; null for none.
     * @param  ?int  $eventKey  The row key of the class it came from, for a grant by completing one (CERT-3); null for none.
     * @param  bool  $overrideUnmetRequirements  Whether to grant although the person does not meet every
     *                                           requirement, recording what is unmet; sent by the grant by
     *                                           hand alone, and asked of {@see RequirementOverrides} whenever
     *                                           it is true. Where everything is met it changes nothing.
     * @return CertificationHolding|Refusal The holding as it now stands, or a refusal with code
     *                                      `permissionNotHeld` for a grant sent past the requirements by a
     *                                      caller who may not send it,
     *                                      `notGrantedByHand` for a grant by hand of a certification not
     *                                      granted so, `requirementsNotMet` for a first grant, or one
     *                                      after a lapse or a revocation, to a person who does not meet
     *                                      every requirement of its joined list, naming what is missing,
     *                                      unless it is sent past them,
     *                                      `certificationHeld` for a holder still current before
     *                                      renewal opens, `renewalMethodNotAllowed` for a renewal by hand
     *                                      of one not renewed by a new grant, for a new holder of one
     *                                      that carries permissions `ownRecord` or `permissionNotHeld`
     *                                      ({@see CarriedPermissionGrants::refusal()}), or `ownRecord` for
     *                                      a grant or renewal to oneself, or to a key's maker, of one a
     *                                      role they hold needs.
     */
    public function grant(Person $person, Certification $certification, GrantMethod $method, ActedBy $by, ?string $note, ?int $eventKey = null, bool $overrideUnmetRequirements = false): CertificationHolding|Refusal
    {
        $overrideRefused = $overrideUnmetRequirements ? $this->overrides->refusal($by, $certification) : null;
        if ($overrideRefused !== null) {
            return $overrideRefused;
        }
        if ($method === GrantMethod::Hand && ! $certification->granted_by_hand) {
            return new Refusal(RefusalCode::NotGrantedByHand, 'This certification is not granted by hand. It is granted by completing its course.', 'The certification is not granted by hand.');
        }
        $today = $this->days->today();
        $now = CarbonImmutable::instance($this->days->now())->utc();

        return $this->connections->connection()->transaction(function () use ($person, $certification, $method, $by, $note, $eventKey, $overrideUnmetRequirements, $today, $now): CertificationHolding|Refusal {
            // Read again under a shared lock: a set of what it carries takes the row for update, so a grant
            // sent with a set is judged by the set.
            $certification = Certification::query()->whereKey($certification->id)->sharedLock()->first() ?? $certification;
            // The holding is taken before the requirements are judged, so a revocation cannot come between
            // the judgement, which reads whether the grant renews, and the grant.
            $holding = CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->lockForUpdate()->first();
            $lacking = $this->lackingRequirements([$person], [$certification])[$person->id][$certification->id] ?? [];
            $unmetRecorded = null;
            if ($lacking !== []) {
                $described = $this->describedOne($certification, $lacking);
                if (! $overrideUnmetRequirements) {
                    return self::requirementsNotMet([$described]);
                }
                $unmetRecorded = self::recorded($described);
            }
            $startsOn = $today;
            $renewal = false;
            if ($holding !== null) {
                $standing = $this->standingOf($holding, $certification, $this->lastGrantOf($holding), $today);
                if ($standing->state === CertificationState::Current) {
                    return new Refusal(
                        RefusalCode::CertificationHeld,
                        $standing->validUntil === null ? 'This person holds this certification already, and it does not expire.' : 'This person holds this certification already. It can be granted again once its renewal opens.',
                        'The person holds the certification, current and before renewal opens.',
                    );
                }
                $renewal = $standing->state !== CertificationState::Lapsed;
                if ($renewal && $method === GrantMethod::Hand && ! $certification->renews_by_grant) {
                    return new Refusal(RefusalCode::RenewalMethodNotAllowed, 'This certification is not renewed by a new grant. It is renewed by its refresher course or by taking its course again.', 'The certification is not renewed by a new grant.');
                }
                $startsOn = $this->standings->renewalStartsOn($standing, $today);
            }
            $refused = $this->carried->refusal($by, $person, $certification, $renewal) ?? $this->ownNeededRefusal($by, $person, $certification);
            if ($refused !== null) {
                return $refused;
            }
            if ($holding === null) {
                $holding = new CertificationHolding([
                    'person_id' => $person->id,
                    'certification_id' => $certification->id,
                    'revoked_at' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'certification_holdings', 'revoked'),
                    'revocation_reason' => null,
                ]);
                $holding->save();
            }
            $grant = new CertificationGrant([
                'certification_holding_id' => $holding->id,
                'method' => $method,
                ...$this->keyColumns->columns($by, 'certification_grants', 'granted'),
                'event_id' => $eventKey,
                'note' => $note,
                'granted_at' => $now,
                'period_starts_on' => $startsOn,
                'unmet_requirements' => $unmetRecorded,
            ]);
            $grant->save();
            if ($holding->wasRecentlyCreated === false) {
                $holding->touch();
            }
            if (! $renewal) {
                $this->newlyCertified->certified($certification->id, $person->id);
            }
            $this->hooks->announce(HookName::CertificationGranted, [
                'personId' => $person->public_id,
                'certificationId' => $certification->public_id,
                'certificationHoldingId' => $holding->public_id,
                'certificationGrantId' => $grant->public_id,
                'method' => $method->value,
                'renewal' => $renewal,
                'periodStartsOn' => $startsOn,
            ]);
            $this->holdingsCache->forget();

            return $holding;
        });
    }

    /**
     * Record a certification an import brings for a person (CERT-12, MIG-22): a holding with one grant by
     * the method `import`, by nobody on record and with no note, whose period starts on the day given.
     * Only a person who has never held the certification is granted it: one with a holding on record,
     * revoked or not, is left as they are, so an import never gives back what was revoked here and a second
     * run changes nothing. A certification that carries permissions is never granted so: no person stands
     * behind an import's grant, so it fails closed, and an admin grants it by hand. One deleted since the
     * caller read it is never granted. Nothing is announced. The certification's row is taken for update, as
     * a grant by hand takes it, so the two take turns. The caller has its actor set.
     *
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What, not deleted.
     * @param  string  $periodStartsOn  The day its period starts, `Y-m-d`.
     * @return bool|Refusal Whether a holding was made, false where the person holds or held one; or a
     *                      refusal with code `permissionNotHeld` for a certification that carries
     *                      permissions, whose words list the person for an admin, or `notFound` for one
     *                      deleted since it was read.
     */
    public function grantFromImport(Person $person, Certification $certification, string $periodStartsOn): bool|Refusal
    {
        $now = CarbonImmutable::instance($this->days->now())->utc();

        return $this->connections->connection()->transaction(function () use ($person, $certification, $periodStartsOn, $now): bool|Refusal {
            $locked = Certification::query()->whereKey($certification->id)->lockForUpdate()->first() ?? $certification;
            if ($locked->retired_at !== null) {
                return new Refusal(RefusalCode::NotFound, "Not granted: {$locked->name} was deleted.", 'An import grants no deleted certification.');
            }
            if (CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id)->exists()) {
                return false;
            }
            if ($this->carried->carries($locked)) {
                return CarriedPermissionGrants::notImported($locked);
            }
            $holding = new CertificationHolding([
                'person_id' => $person->id,
                'certification_id' => $certification->id,
                'revoked_at' => null,
                ...$this->keyColumns->columns(ActedBy::system(), 'certification_holdings', 'revoked'),
                'revocation_reason' => null,
            ]);
            $holding->save();
            (new CertificationGrant([
                'certification_holding_id' => $holding->id,
                'method' => GrantMethod::Import,
                ...$this->keyColumns->columns(ActedBy::system(), 'certification_grants', 'granted'),
                'event_id' => null,
                'note' => null,
                'granted_at' => $now,
                'period_starts_on' => $periodStartsOn,
            ]))->save();
            $this->newlyCertified->certified($certification->id, $person->id);
            $this->holdingsCache->forget();

            return true;
        });
    }

    /**
     * The one question every way of granting asks (CERT-15): of some certifications about to be granted to
     * some people, what each person lacks of each certification's joined list now
     * ({@see CertificationRequirements::unmet()}). One the person holds, not revoked and not lapsed, is renewed
     * and not granted, and asks nothing; a holding revoked or lapsed is granted anew, and asks it all. A fixed
     * number of statements however many people and certifications.
     *
     * @param  list<Person>  $people  The people, whole records where they can be.
     * @param  list<Certification>  $certifications  The certifications about to be granted.
     * @return array<int, array<int, list<JoinedRequirement>>> By the person's row key, then the certification's,
     *                                                         what is not met in the joined list's order; a
     *                                                         person who lacks nothing is left out.
     */
    public function lackingRequirements(array $people, array $certifications): array
    {
        $unmet = $this->requirements->unmet($people, $certifications, \DateTimeImmutable::createFromInterface($this->days->now()));
        if ($unmet === []) {
            return [];
        }
        $byKey = [];
        foreach ($certifications as $certification) {
            $byKey[$certification->id] = $certification;
        }
        $holdings = CertificationHolding::query()->whereIn('person_id', array_keys($unmet))->whereIn('certification_id', array_keys($byKey))->whereNull('revoked_at')->get()->all();
        $last = $this->lastGrants(array_values($holdings));
        $today = $this->days->today();
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? null;
            if ($grant !== null && isset($unmet[$holding->person_id][$holding->certification_id]) && $this->standingOf($holding, $byKey[$holding->certification_id], $grant, $today)->state !== CertificationState::Lapsed) {
                unset($unmet[$holding->person_id][$holding->certification_id]);
                if ($unmet[$holding->person_id] === []) {
                    unset($unmet[$holding->person_id]);
                }
            }
        }

        return $unmet;
    }

    /**
     * The refusal of a grant to a person who does not meet every requirement of the certifications' joined
     * lists (CERT-15), naming each certification with what is missing.
     *
     * @param  non-empty-list<array{id: string, name: string, unmetRequirements: list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>}>  $certifications  Each, as {@see CertificationRequirements::described()} names it.
     */
    public static function requirementsNotMet(array $certifications): Refusal
    {
        return new Refusal(
            RefusalCode::RequirementsNotMet,
            count($certifications) === 1
                ? 'You can\'t grant '.$certifications[0]['name'].' until this person has: '.RequirementWords::listed($certifications[0]['unmetRequirements']).'.'
                : 'You can\'t grant these certifications until this person has what each requires.',
            'The person does not meet every requirement of the certification\'s joined list: its own, and those of an area that marks it as required and of every area above that one.',
            certifications: $certifications,
        );
    }

    /**
     * Revoke a holding now, with a reason. One revoked already is left as it is. Each holding of the
     * holder's of a role that carries the global admin permission and needs the certification is announced
     * as kept working at once (PRM-7). The caller has its actor set.
     *
     * @param  CertificationHolding  $holding  The holding the path named.
     * @param  ActedBy  $by  Who revokes it: a person, an integration key, or the system where nobody on record does.
     * @param  string  $reason  Why, 1 to 500 characters.
     */
    public function revoke(CertificationHolding $holding, ActedBy $by, string $reason): CertificationHolding
    {
        $now = CarbonImmutable::instance($this->days->now())->utc();

        return $this->connections->connection()->transaction(function () use ($holding, $by, $reason, $now): CertificationHolding {
            $locked = CertificationHolding::query()->whereKey($holding->id)->lockForUpdate()->first() ?? throw new \LogicException('A holding is never removed.');
            if ($locked->revoked_at !== null) {
                return $locked;
            }
            $locked->revoked_at = $now;
            $locked->fill($this->keyColumns->columns($by, 'certification_holdings', 'revoked'));
            $locked->revocation_reason = $reason;
            $locked->save();
            $this->hooks->announce(HookName::CertificationRevoked, [
                'personId' => $locked->person->public_id,
                'certificationId' => $locked->certification->public_id,
                'certificationHoldingId' => $locked->public_id,
            ]);
            $this->neededBy->revoked($locked->person_id, $locked->certification_id);
            $this->holdingsCache->forget();

            return $locked;
        });
    }

    /**
     * Where a holding stands on a day, its last grant read already.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  Certification  $certification  Its certification, as it stands now.
     * @param  CertificationGrant  $last  Its last grant.
     * @param  string  $today  The day, `Y-m-d`.
     */
    public function standingOf(CertificationHolding $holding, Certification $certification, CertificationGrant $last, string $today): CertificationStanding
    {
        return $this->standings->standing($certification, $last->period_starts_on, $holding->revoked_at !== null, $today);
    }

    /**
     * The organization's today, `Y-m-d`, the day a standing is asked about.
     */
    public function today(): string
    {
        return $this->days->today();
    }

    /**
     * A holding by its public id.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?CertificationHolding
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? CertificationHolding::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * Whether anybody holds, or held, any of some certifications.
     *
     * @param  list<Certification>  $certifications  The certifications.
     */
    public function anyOf(array $certifications): bool
    {
        return $certifications !== [] && CertificationHolding::query()->whereIn('certification_id', array_map(static fn (Certification $certification): int => $certification->id, $certifications))->exists();
    }

    /**
     * Which of some certifications a person holds today in a state that counts, current or due for renewal
     * (CERT-6): asked of a course's requirements when a seat is given (CERT-5), in two statements.
     *
     * @param  Person  $person  The person.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return list<int> The row keys of those that count, each once.
     */
    public function countingOf(Person $person, array $certificationKeys): array
    {
        return $this->countingOfEach([$person->id], $certificationKeys)[$person->id] ?? [];
    }

    /**
     * Which of some certifications each of some people holds today in a state that counts, as
     * {@see countingOf()} answers it for one, in two statements for them all.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<int>> By the person's row key, the row keys of those that count, each once; a person who holds none that counts is left out.
     */
    public function countingOfEach(array $personKeys, array $certificationKeys): array
    {
        if ($personKeys === [] || $certificationKeys === []) {
            return [];
        }
        $holdings = CertificationHolding::query()->with('certification')->whereIn('person_id', $personKeys)->whereIn('certification_id', $certificationKeys)->whereNull('revoked_at')->get()->all();
        $last = $this->lastGrants(array_values($holdings));
        $today = $this->days->today();
        $counting = [];
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? null;
            if ($grant !== null && $this->standingOf($holding, $holding->certification, $grant, $today)->state->counts()) {
                $counting[$holding->person_id][] = $holding->certification_id;
            }
        }

        return array_map(static fn (array $keys): array => array_values(array_unique($keys)), $counting);
    }

    /**
     * The people who hold a certification today in a state that counts, current or due for renewal, as
     * {@see CertificationStandings} works it out: one query of their row keys, for a query of people to
     * keep to.
     *
     * @param  int  $certificationKey  The certification's row key.
     */
    public function holdersNow(int $certificationKey): QueryBuilder
    {
        [$counting, $bindings] = $this->standings->countingCondition($this->days->today());

        return CertificationHolding::query()->toBase()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.certification_id', $certificationKey)
            ->whereRaw($counting, $bindings)
            ->select('certification_holdings.person_id');
    }

    /**
     * The people who hold a certification today in a state that can still be renewed, current, due for
     * renewal or expired ({@see CertificationState::renewable()}), as {@see CertificationStandings} works it
     * out: one query of their row keys, for a query of people to keep to. It is what a document for the
     * certification's holders is read by (CNT-7); everything else asks {@see holdersNow()}.
     *
     * @param  int  $certificationKey  The certification's row key.
     */
    public function holdersWhileRenewable(int $certificationKey): QueryBuilder
    {
        $today = $this->days->today();
        [$current, $currentBindings] = $this->standings->condition(CertificationState::Current, $today);
        [$due, $dueBindings] = $this->standings->condition(CertificationState::DueForRenewal, $today);
        [$expired, $expiredBindings] = $this->standings->condition(CertificationState::Expired, $today);

        return CertificationHolding::query()->toBase()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.certification_id', $certificationKey)
            ->whereRaw("({$current} OR {$due} OR {$expired})", [...$currentBindings, ...$dueBindings, ...$expiredBindings])
            ->select('certification_holdings.person_id');
    }

    /**
     * The people who hold every certification required to enter ({@see Certifications::requiredToEnter()}),
     * each in a state that counts today as the access decision counts a holding (CERT-6, ACC-2 step 7): not
     * revoked, with a grant, current or due for renewal by its last grant, as {@see CertificationStandings}
     * works it out. Where nothing is required to enter, everyone holds it. One statement, for a query of
     * people to keep to.
     *
     * @return QueryBuilder The people's row keys.
     */
    public function holdersOfEveryRequiredToEnter(): QueryBuilder
    {
        [$condition, $bindings] = $this->standings->countingCondition($this->days->today());
        $counting = CertificationHolding::query()->toBase()->selectRaw('1')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereColumn('certification_holdings.person_id', 'holder.id')
            ->whereColumn('certification_holdings.certification_id', 'required.certification_id')
            ->whereExists(static fn (QueryBuilder $grants): QueryBuilder => $grants->selectRaw('1')->from('certification_grants')->whereColumn('certification_grants.certification_holding_id', 'certification_holdings.id'))
            ->whereRaw($condition, $bindings);
        $lacking = $this->connections->connection()->table(Certifications::requiredToEnter()->toBase(), 'required')->selectRaw('1')->whereNotExists($counting);

        return $this->connections->connection()->table('people', 'holder')->select('holder.id')->whereNotExists($lacking);
    }

    /**
     * The holdings of some people of some certifications, revoked ones included, each with every grant
     * made under it, in three statements however many people are asked about.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<HoldingRecord>> By the person's row key; a person who holds none is left out.
     */
    public function recordsOf(array $personKeys, array $certificationKeys): array
    {
        if ($personKeys === [] || $certificationKeys === []) {
            return [];
        }
        $holdings = CertificationHolding::query()->with('certification')->whereIn('person_id', array_values(array_unique($personKeys)))->whereIn('certification_id', array_values(array_unique($certificationKeys)))->orderBy('id')->get()->all();
        if ($holdings === []) {
            return [];
        }
        $grants = [];
        foreach (CertificationGrant::query()->whereIn('certification_holding_id', array_map(static fn (CertificationHolding $holding): int => $holding->id, $holdings))->orderBy('id')->get()->all() as $grant) {
            $grants[$grant->certification_holding_id][] = $grant;
        }
        $records = [];
        foreach ($holdings as $holding) {
            $records[$holding->person_id][] = new HoldingRecord($holding, $grants[$holding->id] ?? []);
        }

        return $records;
    }

    /**
     * Which certifications some holdings of one person gave in a state that counts, current or due for
     * renewal, at a moment (CERT-6): each holding not revoked by then, as its last grant made by then
     * stands on that moment's day. Asked of now, it is {@see countingOf()}.
     *
     * @param  list<HoldingRecord>  $records  The person's holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of the certifications that counted, each once.
     */
    public function countingAt(array $records, \DateTimeImmutable $at): array
    {
        return $this->standingAt($records, $at, static fn (CertificationState $state): bool => $state->counts());
    }

    /**
     * Which certifications some holdings of one person gave in a state that can still be renewed, current,
     * due for renewal or expired ({@see CertificationState::renewable()}), at a moment: each holding not
     * revoked by then, as its last grant made by then stands on that moment's day, as {@see countingAt()}
     * reads it. It is what a document for a certification's holders is read by (CNT-7).
     *
     * @param  list<HoldingRecord>  $records  The person's holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of the certifications that could be renewed, each once.
     */
    public function renewableAt(array $records, \DateTimeImmutable $at): array
    {
        return $this->standingAt($records, $at, static fn (CertificationState $state): bool => $state->renewable());
    }

    /**
     * Which certifications some holdings of one person were granted at or after a moment, whatever became
     * of the grant since.
     *
     * @param  list<HoldingRecord>  $records  The person's holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of the certifications, each once.
     */
    public function grantedSince(array $records, \DateTimeImmutable $at): array
    {
        $granted = [];
        foreach ($records as $record) {
            foreach ($record->grants as $grant) {
                if ($grant->granted_at->toDateTimeImmutable() >= $at) {
                    $granted[] = $record->holding->certification_id;
                }
            }
        }

        return array_values(array_unique($granted));
    }

    /**
     * The last grant of each holding, by the holding's row key, in one statement.
     *
     * @param  list<CertificationHolding>  $holdings  The holdings.
     * @return array<int, CertificationGrant>
     */
    public function lastGrants(array $holdings): array
    {
        if ($holdings === []) {
            return [];
        }
        $last = [];
        $keys = array_values(array_unique(array_map(static fn (CertificationHolding $holding): int => $holding->id, $holdings)));
        foreach (CertificationGrant::query()->whereIn('certification_holding_id', $keys)->whereRaw('id = (SELECT MAX(newest.id) FROM certification_grants newest WHERE newest.certification_holding_id = certification_grants.certification_holding_id)')->get() as $grant) {
            $last[$grant->certification_holding_id] = $grant;
        }

        return $last;
    }

    /**
     * One page of the holdings a caller reaches, revoked ones included, by the holder's name: the others are
     * left out in the query before the page is cut, so neither a count nor an empty page tells of them.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?CertificationReach  $reach  Only the holdings of the certifications a caller's limits reach; null for every holding.
     * @param  ?Certification  $certification  Only the holdings of this certification; null for any.
     * @param  ?CertificationState  $state  Only the holdings that stand so today; null for any.
     * @param  RowsReach  $rows  The rows the caller reaches by the list's permission ({@see listQuery()}).
     * @param  ?literal-string  $carries  Only the holdings of the certifications that carry any permission, as this SQL condition on `certifications` says; null for any.
     * @return Page<CertificationHolding>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?CertificationReach $reach, ?Certification $certification, ?CertificationState $state, RowsReach $rows, ?string $carries = null): Page|Refusal
    {
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $this->listQuery($reach, $certification, $state, $this->days->today(), $rows, $carries);

        /** @var Page<CertificationHolding>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The query the list of holdings pages, unpaged: the holdings a caller reaches, revoked ones
     * included, by the holder's name and then as made, each read with its holder's name. The list and the
     * report of it both read through it.
     *
     * @param  ?CertificationReach  $reach  Only the holdings of the certifications a caller's limits reach; null for every holding.
     * @param  ?Certification  $certification  Only the holdings of this certification; null for any.
     * @param  ?CertificationState  $state  Only the holdings that stand so on the day; null for any.
     * @param  string  $day  The day a state is asked about, `Y-m-d`.
     * @param  ?RowsReach  $rows  The rows a caller reaches by the list's permission, which keeps a holding of a certification under a course's limit to that course's students, both together (PRM-5); null for every holding the certifications reached give.
     * @param  ?literal-string  $carries  Only the holdings of the certifications that carry any permission, as this SQL condition on `certifications` says; null for any.
     * @return Builder<CertificationHolding>
     */
    public function listQuery(?CertificationReach $reach, ?Certification $certification, ?CertificationState $state, string $day, ?RowsReach $rows, ?string $carries = null): Builder
    {
        $query = CertificationHolding::query()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->join('people', 'people.id', '=', 'certification_holdings.person_id')
            ->select(['certification_holdings.*', 'people.display_name']);
        if ($rows !== null && ! $rows->every) {
            self::keepReached($query->getQuery(), $reach, $rows);
        } elseif ($reach !== null) {
            $reach->keep($query->getQuery(), 'certifications');
        }
        if ($certification !== null) {
            $query->where('certification_holdings.certification_id', $certification->id);
        }
        if ($state !== null) {
            [$condition, $bindings] = $this->standings->condition($state, $day);
            $query->whereRaw($condition, $bindings);
        }
        if ($carries !== null) {
            $query->whereRaw($carries);
        }

        return $query->orderBy('people.display_name')->orderBy('certification_holdings.id');
    }

    /**
     * Keep a query of holdings to those a caller reaches who does not reach every one (PRM-5): a holding of a
     * certification under an area of their limits; one of a certification a limited course grants or
     * refreshes only where its holder is that course's student, both together; and their own, where the
     * list gives them.
     *
     * @param  QueryBuilder  $query  The query, which joins `certifications`; changed in place.
     * @param  ?CertificationReach  $reach  The certifications the caller's limits reach.
     * @param  RowsReach  $rows  The rows the caller reaches.
     */
    private static function keepReached(QueryBuilder $query, ?CertificationReach $reach, RowsReach $rows): void
    {
        $query->where(static function (QueryBuilder $reached) use ($reach, $rows): void {
            $reached->whereRaw('false');
            if ($reach !== null && $reach->areaKeys !== []) {
                $reached->orWhereIn('certifications.area_id', $reach->areaKeys);
            }
            foreach ($rows->students as $courseKey => $students) {
                $reached->orWhere(static fn (QueryBuilder $one): QueryBuilder => $one
                    ->where(static fn (QueryBuilder $course): QueryBuilder => $course->where('certifications.course_id', $courseKey)->orWhere('certifications.refresher_course_id', $courseKey))
                    ->whereIn('certification_holdings.person_id', $students));
            }
            if ($rows->own !== []) {
                $reached->orWhereIn('certification_holdings.person_id', $rows->own);
            }
        });
    }

    /**
     * One page of one person's holdings that a caller reaches, revoked ones included, by the
     * certification's name, the newest holding of one certification first.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?CertificationReach  $reach  Only the holdings of the certifications a caller's limits reach; null for every one of the person's.
     * @return Page<CertificationHolding>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageOfPerson(Person $person, PageRequest $page, ?CertificationReach $reach): Page|Refusal
    {
        $query = CertificationHolding::query()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.person_id', $person->id)
            ->select(['certification_holdings.*', 'certifications.name']);
        if ($reach !== null) {
            $reach->keep($query->getQuery(), 'certifications');
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('certifications.name')->orderByDesc('certification_holdings.id');

        /** @var Page<CertificationHolding>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * One page of a holding's grants, the newest first.
     *
     * @param  CertificationHolding  $holding  The holding.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<CertificationGrant>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function grantsPage(CertificationHolding $holding, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = CertificationGrant::query()->where('certification_holding_id', $holding->id)->orderByDesc('id');

        /** @var Page<CertificationGrant>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * Move every holding and grant that names a person merged into another to the person kept, through
     * the audit path. Where both hold one certification not revoked, the holding that counts longer stays,
     * the later to end, and the other is revoked first, so the person kept holds one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        $from = $merge->from;
        $to = $merge->to;
        $today = $this->days->today();
        $now = CarbonImmutable::instance($this->days->now())->utc();
        $by = $merge->by?->personId === null ? null : Person::query()->where('public_id', $merge->by->personId->value)->first();
        $revoker = $merge->actedBy ?? ActedBy::personOrSystem($by);
        $moved = CertificationHolding::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get()->all();
        $kept = [];
        foreach (CertificationHolding::query()->where('person_id', $to->id)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get() as $holding) {
            $kept[$holding->certification_id] = $holding;
        }
        $last = $this->lastGrants([...$moved, ...array_values($kept)]);
        foreach ($moved as $holding) {
            $other = $holding->revoked_at === null ? ($kept[$holding->certification_id] ?? null) : null;
            if ($other !== null) {
                $mine = $this->standingOf($holding, $holding->certification, $last[$holding->id], $today);
                $theirs = $this->standingOf($other, $other->certification, $last[$other->id], $today);
                $loser = self::endsLater($mine, $theirs) ? $other : $holding;
                $loser->revoked_at = $now;
                $loser->fill($this->keyColumns->columns($revoker, 'certification_holdings', 'revoked'));
                $loser->revocation_reason = 'Two records of the same person were merged, and the other holding of this certification was kept.';
                $loser->save();
            }
            $holding->person_id = $to->id;
            $holding->save();
        }
        foreach (CertificationHolding::query()->where('revoked_by_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $holding) {
            $holding->revoked_by_person_id = $to->id;
            $holding->save();
        }
        foreach (CertificationGrant::query()->where('granted_by_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $grant) {
            $grant->granted_by_person_id = $to->id;
            $grant->save();
        }
        $this->holdingsCache->forget();
    }

    /**
     * Whether one standing counts for longer than another: one that never expires before one that does,
     * and otherwise the later last day it may be renewed.
     *
     * @param  CertificationStanding  $one  The first.
     * @param  CertificationStanding  $other  The second.
     */
    private static function endsLater(CertificationStanding $one, CertificationStanding $other): bool
    {
        if ($one->renewableUntil === null || $other->renewableUntil === null) {
            return $one->renewableUntil === null && $other->renewableUntil !== null;
        }

        return $one->renewableUntil > $other->renewableUntil;
    }

    /**
     * Which certifications some holdings of one person gave at a moment in a state a test keeps: each
     * holding not revoked by then, as its last grant made by then stands on that moment's day.
     *
     * @param  list<HoldingRecord>  $records  The person's holdings.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  \Closure(CertificationState): bool  $kept  Whether a holding in a state is kept.
     * @return list<int> The row keys of the certifications kept, each once.
     */
    private function standingAt(array $records, \DateTimeImmutable $at, \Closure $kept): array
    {
        $day = $this->days->dayOf($at);
        $found = [];
        foreach ($records as $record) {
            $holding = $record->holding;
            if ($holding->revoked_at !== null && $holding->revoked_at->toDateTimeImmutable() <= $at) {
                continue;
            }
            $last = null;
            foreach ($record->grants as $grant) {
                if ($grant->granted_at->toDateTimeImmutable() <= $at) {
                    $last = $grant;
                }
            }
            if ($last !== null && $kept($this->standings->standing($holding->certification, $last->period_starts_on, false, $day)->state)) {
                $found[] = $holding->certification_id;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * What a person lacks of one certification, as the refusal `requirementsNotMet` names it.
     *
     * @param  Certification  $certification  The certification.
     * @param  non-empty-list<JoinedRequirement>  $lacking  What the person lacks of its joined list, in its order.
     * @return array{id: string, name: string, unmetRequirements: non-empty-list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>}
     *
     * @throws \LogicException When what is lacking is not described, which a joined list never leaves.
     */
    private function describedOne(Certification $certification, array $lacking): array
    {
        $described = $this->requirements->described([$certification->id => $lacking], [$certification])[0] ?? null;
        if ($described === null || $described['unmetRequirements'] === []) {
            throw new \LogicException('What a person lacks of a certification is always described.');
        }

        return $described;
    }

    /**
     * What a grant past the requirements records of them: each as it stood, the agreement by its public id
     * and its title at that moment.
     *
     * @param  array{id: string, name: string, unmetRequirements: list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>}  $described  What is unmet, as {@see describedOne()} names it.
     * @return list<array{type: string, document: ?array{id: string, title: string}, accepts: ?string}>
     */
    private static function recorded(array $described): array
    {
        return array_map(static fn (array $item): array => [
            'type' => $item['type'],
            'document' => $item['document'] === null ? null : ['id' => $item['document']['id'], 'title' => $item['document']['title']],
            'accepts' => $item['accepts'],
        ], $described['unmetRequirements']);
    }

    /**
     * A holding's last grant.
     *
     * @param  CertificationHolding  $holding  The holding, which has one.
     */
    private function lastGrantOf(CertificationHolding $holding): CertificationGrant
    {
        return CertificationGrant::query()->where('certification_holding_id', $holding->id)->orderByDesc('id')->first() ?? throw new \LogicException('A holding has a grant.');
    }

    /**
     * The refusal of a grant to oneself, or by a key to its maker, of a certification that a role the
     * grantee holds in date needs, a renewal included; none for the system's own act, for another
     * person, or where no such role needs it.
     *
     * @param  ActedBy  $by  Who grants it.
     * @param  Person  $person  Who would hold it.
     * @param  Certification  $certification  What.
     */
    private function ownNeededRefusal(ActedBy $by, Person $person, Certification $certification): ?Refusal
    {
        if ($by->isSystem() || ! $this->responsible->is($by, $person->id)) {
            return null;
        }
        if (($this->neededBy->rolesNeeding([$person->id], [$certification->id])[$person->id][$certification->id] ?? []) === []) {
            return null;
        }

        return new Refusal(
            RefusalCode::OwnRecord,
            "You can't grant yourself {$certification->name}: a role you hold needs it. Another person who may grant it can.",
            'A role the person holds needs the certification, and nobody grants or renews it for themselves, nor a key for its maker.',
        );
    }
}
