<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationDetails;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A certification defined, granted and revoked for a list of people kept as its holders, as the contract
 * for such a list answers it (CERT-4, CERT-9, CERT-11).
 *
 * It defines through {@see Certifications} and grants and revokes through {@see CertificationHoldings},
 * asking the one permission function of the caller what granting and revoking ask, so a caller who may not
 * grant a certification on its own page may not grant it here either; an import's grant has no caller and
 * is the system's own act (PRM-7). Who holds one is read from the
 * holdings each time, a holding current or due for renewal counting (CERT-6).
 */
final readonly class HandGrants implements CertificationRepository
{
    /**
     * @param  Certifications  $certifications  Defines a certification and finds one.
     * @param  CertificationHoldings  $holdings  Grants and revokes.
     * @param  CertificationStatuses  $statuses  The condition of a holding that counts.
     * @param  ActedByCaller  $actors  Who a caller grants and revokes as: its person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the grant and the holding keep the key yet.
     * @param  Authorizer  $permissions  Whether the caller may grant, revoke and define.
     * @param  CursorPager  $pager  Pages the holders.
     * @param  MembershipDays  $days  The organization's today, which an import's grant starts on.
     */
    public function __construct(
        private Certifications $certifications,
        private CertificationHoldings $holdings,
        private CertificationStatuses $statuses,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private Authorizer $permissions,
        private CursorPager $pager,
        private MembershipDays $days,
    ) {}

    /**
     * Whether the caller may define a certification of no area, which a system admin defines
     * (CERT-1), and grant it.
     *
     * @param  Caller  $caller  Who is calling.
     * @return true|Refusal A refusal with code `permissionMissing`, or `secondFactorNeeded`.
     */
    #[\Override]
    public function checkCreateAndGrant(Caller $caller): true|Refusal
    {
        foreach ([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationHoldingCreate] as $permission) {
            $may = $this->permissions->checkAllRecords($caller, $permission);
            if ($may !== true) {
                return $may->code === RefusalCode::SecondFactorNeeded ? $may : StandardRefusals::permissionMissing($permission);
            }
        }

        return true;
    }

    /**
     * Define it.
     *
     * @param  string  $name  Its name.
     */
    #[\Override]
    public function create(string $name): Certification
    {
        return $this->certifications->create(new CertificationDetails($name, '', null, null, 0, 0, [RenewalMethod::Grant], null, null));
    }

    /**
     * The certification, locked.
     *
     * @param  int  $key  Its row key.
     */
    #[\Override]
    public function findForUpdate(int $key): ?Certification
    {
        $certification = $this->certifications->byKeys([$key])[$key] ?? null;

        return $certification === null ? null : $this->certifications->inUseForUpdate($certification->public_id);
    }

    /**
     * Grant it by hand.
     *
     * @param  ?Caller  $caller  Who is calling; null for none.
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What.
     * @return true|Refusal What {@see CertificationHoldings::grant()} refuses, the caller's refusal,
     *                      `noCredential` for a caller that is neither a person on file nor a key alone, or
     *                      `unavailable` for a key while the update that keeps it has not run.
     */
    #[\Override]
    public function grant(?Caller $caller, Person $person, Certification $certification): true|Refusal
    {
        $by = ActedBy::system();
        if ($caller !== null) {
            $may = $this->permissions->checkRecord($caller, Permission::CertificationsCertificationHoldingCreate, $certification);
            if ($may !== true) {
                return self::refused($may, Permission::CertificationsCertificationHoldingCreate);
            }
            $by = $this->actors->of($caller);
            if ($by === null) {
                return StandardRefusals::noCredential();
            }
            $pending = $this->keyColumns->refusal($by, 'grant certifications', ['certification_grants.granted_by_integration_key_id', 'certification_holdings.revoked_by_integration_key_id']);
            if ($pending !== null) {
                return $pending;
            }
        }
        $granted = $this->holdings->grant($person, $certification, GrantMethod::Hand, $by, null);

        return $granted instanceof Refusal ? $granted : true;
    }

    /**
     * Grant it as an import grants one ({@see CertificationHoldings::grantFromImport()}), its period starting
     * on the organization's today.
     *
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What.
     */
    #[\Override]
    public function grantFromImport(Person $person, Certification $certification): bool|Refusal
    {
        return $this->holdings->grantFromImport($person, $certification, $this->days->today());
    }

    /**
     * Revoke the holding that counts.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The holder.
     * @param  Certification  $certification  What.
     * @param  string  $reason  Why.
     * @return bool|Refusal False for none that counts. A refusal: the caller's; `noCredential` for a
     *                      caller that is neither a person on file nor a key alone; `unavailable` for a key
     *                      while the update that keeps it has not run.
     */
    #[\Override]
    public function revoke(Caller $caller, Person $person, Certification $certification, string $reason): bool|Refusal
    {
        $holding = CertificationHolding::query()->where('person_id', $person->id)->where('certification_id', $certification->id)->whereNull('revoked_at')->lockForUpdate()->first();
        if ($holding === null || $this->listHolders($certification->id, [$person->id]) === []) {
            return false;
        }
        $may = $this->permissions->checkRecord($caller, Permission::CertificationsCertificationHoldingRevoke, $holding);
        if ($may !== true) {
            return self::refused($may, Permission::CertificationsCertificationHoldingRevoke);
        }
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'revoke certifications', ['certification_holdings.revoked_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $this->holdings->revoke($holding, $by, $reason);

        return true;
    }

    /**
     * Which of them hold it.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    #[\Override]
    public function listHolders(int $certificationKey, array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), $this->counting($certificationKey)->whereIn('certification_holdings.person_id', array_values(array_unique($personKeys)))->pluck('certification_holdings.person_id')->all())));
    }

    /**
     * One page of the holders a caller may be shown: every holder is read, those not shown are left out,
     * and only then is the page cut.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of every holder, those the page may show.
     * @return Page<Person>|Refusal
     */
    #[\Override]
    public function listHoldersPage(int $certificationKey, PageRequest $page, \Closure $shown): Page|Refusal
    {
        $holders = Person::query()->whereIn('id', $this->counting($certificationKey)->select('certification_holdings.person_id'))->orderBy('id')->get()->all();
        $kept = array_map(static fn (Person $person): int => $person->id, $shown(array_values($holders)));
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = Person::query()->whereKey($kept)->orderBy('display_name')->orderBy('id');

        /** @var Page<Person>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * Every holder of each certification, read with their holdings in one statement.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Person>>
     */
    #[\Override]
    public function listHoldersByCertification(array $certificationKeys): array
    {
        if ($certificationKeys === []) {
            return [];
        }
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->statuses->countingCondition($today);
        $rows = Person::query()->join('certification_holdings', 'certification_holdings.person_id', '=', 'people.id')
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->whereIn('certification_holdings.certification_id', array_values(array_unique($certificationKeys)))
            ->whereRaw($counting, $countingBindings)
            ->select('people.*')->selectRaw('certification_holdings.certification_id AS held_certification_id')
            ->orderBy('people.id')->get()->all();
        $holders = [];
        foreach ($rows as $person) {
            $holders[(int) $person->getAttribute('held_certification_id')][$person->id] = $person;
        }

        return array_map(static fn (array $people): array => array_values($people), $holders);
    }

    /**
     * The certifications.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        return $this->certifications->byKeys($keys);
    }

    /**
     * The holdings of a certification that count today, joined to it.
     *
     * @param  int  $certificationKey  The certification's row key.
     */
    private function counting(int $certificationKey): QueryBuilder
    {
        $today = $this->holdings->today();
        [$counting, $countingBindings] = $this->statuses->countingCondition($today);

        return CertificationHolding::query()->getQuery()
            ->join('certifications', 'certifications.id', '=', 'certification_holdings.certification_id')
            ->where('certification_holdings.certification_id', $certificationKey)
            ->whereRaw($counting, $countingBindings);
    }

    /**
     * The refusal of a caller the permission function did not let through: the second factor where only
     * that stands in the way, and otherwise the permission missing, since the program's page shows the
     * certification already.
     *
     * @param  Refusal  $result  The permission function's answer.
     * @param  Permission  $permission  The permission asked.
     */
    private static function refused(Refusal $result, Permission $permission): Refusal
    {
        return $result->code === RefusalCode::SecondFactorNeeded ? $result : StandardRefusals::permissionMissing($permission);
    }
}
