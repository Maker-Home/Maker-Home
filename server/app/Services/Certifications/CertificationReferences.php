<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\ResolveInputIds;
use App\Models\Certifications\Certification;
use App\Models\Programs\Program;
use App\Services\Programs\Programs;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The records an operation of the certifications part names in its body (docs/design.md CERT-1, CERT-4,
 * PRM-5, SEC-10): a certification, found, not deleted, taken for update until the operation's
 * transaction ends (a read's under no lock) and asked of the one permission function with the operation's own
 * permission; and a program, found and not retired. One that does not exist, is deleted or retired, or is not the caller's is
 * answered alike, `unknownReference`, so an area's steward cannot tell a certification outside their area
 * from none.
 */
final readonly class CertificationReferences
{
    /**
     * @param  Certifications  $certifications  Finds a certification.
     * @param  Programs  $programs  Finds a program.
     * @param  Authorizer  $permissions  Whether the caller reaches a certification.
     */
    public function __construct(
        private Certifications $certifications,
        private Programs $programs,
        private Authorizer $permissions,
    ) {}

    /**
     * The certification a body names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  string  $certificationId  The certification's id as sent.
     * @param  string  $field  The field that named it.
     * @return Certification|Refusal A refusal with code `unknownReference` for a certification not found,
     *                               or that the second factor is needed where only that stands in the way.
     */
    public function certification(Caller $caller, Permission $permission, string $certificationId, string $field): Certification|Refusal
    {
        $certification = $this->certifications->inUseForUpdate($certificationId);
        $result = $certification === null ? null : $this->permissions->checkRecord($caller, $permission, $certification);
        if ($result === true) {
            return $certification;
        }
        if ($result instanceof Refusal && $result->code === RefusalCode::SecondFactorNeeded) {
            return $result;
        }

        return self::unknown($field);
    }

    /**
     * The certifications a read names, found in one statement and taken under no lock, since a read changes
     * nothing, each asked of the one permission function with the read's permission, in the order sent.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The read's permission.
     * @param  list<string>  $certificationIds  The certifications' ids as sent.
     * @param  string  $field  The field that named them.
     * @return list<Certification>|Refusal The certifications, in the order sent; a refusal with code
     *                                     `unknownReference`, the same for each, at the first not found, deleted
     *                                     or out of the caller's reach, or that the second factor is needed
     *                                     where only that stands in the way.
     */
    public function certificationsToRead(Caller $caller, Permission $permission, array $certificationIds, string $field): array|Refusal
    {
        $found = $this->certifications->inUseAmong($certificationIds);
        $certifications = [];
        foreach ($certificationIds as $certificationId) {
            $certification = $found[$certificationId] ?? null;
            $result = $certification === null ? null : $this->permissions->checkRecord($caller, $permission, $certification);
            if ($result instanceof Refusal && $result->code === RefusalCode::SecondFactorNeeded) {
                return $result;
            }
            if ($certification === null || $result !== true) {
                return self::unknown($field);
            }
            $certifications[] = $certification;
        }

        return $certifications;
    }

    /**
     * The program a body names, or none.
     *
     * @param  ?string  $programId  The program's id as sent; null where the body names none.
     * @param  string  $field  The field that named it.
     * @return Program|Refusal|null Null for none; a refusal with code `unknownReference` for a program not
     *                              found or retired.
     */
    public function programOrNone(?string $programId, string $field): Program|Refusal|null
    {
        if ($programId === null) {
            return null;
        }
        $program = $this->programs->record($programId);

        return $program !== null && $program->retired_at === null ? $program : self::unknownProgram($field);
    }

    /**
     * The refusal of a body that names a program the caller may not use, alike for one not found, retired, or out
     * of the caller's reach.
     *
     * @param  string  $field  The field that named it.
     */
    public static function unknownProgram(string $field): Refusal
    {
        return self::unknown($field);
    }

    /**
     * The refusal of a body that names a record the caller may not use.
     *
     * @param  string  $field  The field.
     */
    private static function unknown(string $field): Refusal
    {
        return ResolveInputIds::unknown($field);
    }
}
