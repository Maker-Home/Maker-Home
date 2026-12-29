<?php

declare(strict_types=1);

namespace App\Contracts\Certifications;

use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;

/**
 * What another part asks of the certifications part to keep a list of people as the holders of one
 * certification (CERT-1, CERT-4, CERT-9, CERT-11): it defines one, grants it by hand or as an import
 * grants one, and revokes it through the certifications part's own grant and revocation, asking of the caller what the
 * operations of that part ask, and says who holds it in a state that counts, current or due for renewal
 * (CERT-6). Who holds it is worked out each time from the holdings, and kept nowhere else (P6).
 */
interface CertificationRepository
{
    /**
     * Whether the caller may define a certification of no area and grant it: they hold both
     * permissions for every record.
     *
     * @param  Caller  $caller  Who is calling.
     * @return true|Refusal A refusal with code `permissionMissing`, or `secondFactorNeeded`.
     */
    public function checkCreateAndGrant(Caller $caller): true|Refusal;

    /**
     * Define a certification of no area, valid until revoked, and renewed by a
     * new grant, inside the caller's transaction. The caller has its actor set.
     *
     * @param  string  $name  Its name, 1 to 100 characters.
     */
    public function create(string $name): Certification;

    /**
     * A certification by its row key, not deleted, taken for update until the caller's transaction ends.
     *
     * @param  int  $key  Its row key.
     * @return ?Certification Null for one deleted.
     */
    public function findForUpdate(int $key): ?Certification;

    /**
     * Grant a person a certification by hand, as the caller, where the caller may grant that one. The
     * caller has its actor set.
     *
     * @param  ?Caller  $caller  Who is calling; null for a part that asks no caller, such as the samples, which grants as nobody on record.
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What, not deleted, taken for update in the caller's transaction.
     * @return true|Refusal A refusal with code `permissionMissing` or `secondFactorNeeded` for a caller who
     *                      may not grant it, or what the grant refuses: `requirementsNotMet`,
     *                      `certificationHeld`, `renewalMethodNotAllowed`, `ownRecord` or `permissionNotHeld`.
     */
    public function grant(?Caller $caller, Person $person, Certification $certification): true|Refusal;

    /**
     * Grant a person a certification as an import grants one, by nobody on record, its period starting
     * today (CERT-12, MIG-6): to anyone who does not hold one that counts, whatever it carries, since an import is the
     * system's own act (PRM-7). The caller has its actor set.
     *
     * @param  Person  $person  Who is granted it.
     * @param  Certification  $certification  What, not deleted.
     * @return bool|Refusal Whether a grant was made, false where the person holds one that counts; or a refusal with
     *                      code `notFound` for one deleted since it was read.
     */
    public function grantFromImport(Person $person, Certification $certification): bool|Refusal;

    /**
     * End a person's holding of a certification that counts, as a revocation with a reason, as the caller,
     * where the caller may revoke it. The caller has its actor set.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The holder.
     * @param  Certification  $certification  What.
     * @param  string  $reason  Why, 1 to 500 characters.
     * @return bool|Refusal False where the person holds none that counts; a refusal with code
     *                      `permissionMissing` or `secondFactorNeeded` for a caller who may not revoke it.
     */
    public function revoke(Caller $caller, Person $person, Certification $certification, string $reason): bool|Refusal;

    /**
     * Which of some people hold a certification in a state that counts today.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those who hold it, each once.
     */
    public function listHolders(int $certificationKey, array $personKeys): array;

    /**
     * One page of the people who hold a certification in a state that counts today, by name, of those a
     * caller may be shown: the others are left out before the page is cut.
     *
     * @param  int  $certificationKey  The certification's row key.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of every holder, those the page may show.
     * @return Page<Person>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function listHoldersPage(int $certificationKey, PageRequest $page, \Closure $shown): Page|Refusal;

    /**
     * The people who hold each of some certifications in a state that counts today, every one of them, in
     * one statement: a caller keeps to those it may show.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<Person>> By the certifications' row keys, each holder once; a certification no one holds is left out.
     */
    public function listHoldersByCertification(array $certificationKeys): array;

    /**
     * Some certifications by their row keys, deleted or not.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification> By the row key.
     */
    public function getByKeys(array $keys): array;
}
