<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\NamedReadPathRecordResource;
use App\Http\Controllers\Api\Agreements\ListPersonAgreements;
use App\Http\Resources\Agreements\AgreementSignature as SignatureResource;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A signature of an agreement as the list of its person's agreements gives it, the record that holds its scan,
 * built again under the signature's row lock, the lock a scan set on it takes, for the check of a write's
 * `If-Match` (API-26, AGR-7). A signature has no read of one, so this is its row among its
 * agreement's signatures, and nothing to a caller the list's permission does not reach for its person
 * ({@see ReadPermission}), who so drew no version.
 */
final readonly class SignatureRecordResource implements NamedReadPathRecordResource
{
    /** The path parameter that names a signature. */
    public const string PARAMETER = 'agreementSignatureId';

    /**
     * @param  PersonAgreementsInclude  $agreements  The list's row of the signature.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares, for the person.
     */
    public function __construct(
        private PersonAgreementsInclude $agreements,
        private ReadPermission $reads,
    ) {}

    /**
     * The list of the person's agreements, whose rows give their signatures.
     *
     * @return class-string
     */
    #[\Override]
    public function read(): string
    {
        return ListPersonAgreements::class;
    }

    /**
     * Lock the signature the path names, and answer it as the list gives it; nothing where the list would refuse
     * the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the signature among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?SignatureResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        $person = $named instanceof AgreementSignature ? Person::query()->find($named->person_id) : null;
        if (! $named instanceof AgreementSignature || ! $person instanceof Person || ! $this->reads->isGrantedFor($caller, ListPersonAgreements::class, $person)) {
            return null;
        }
        $locked = AgreementSignature::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked === null ? null : $this->agreements->signature($locked);
    }
}
