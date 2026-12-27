<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Contract\CatalogueId;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\PublicId;
use Tests\Unit\Api\RecordIdsTest;

/**
 * The one table of the names under which an operation's input names a record by its id (API-1,
 * PRM-15): each key name, at any depth of a body, to the path parameter whose resolver finds its record
 * ({@see PathRecords}). A name is resolved only where it is listed here or a request declares its form
 * ({@see NotARecord}, {@see IdTypedBy},
 * {@see PartOf}, {@see CatalogueId}); a name is never resolved by
 * guessing from its last word, so an outside system's id is never taken for a record of this one. A key that
 * ends in `Ids`, or one listed for a list, names a list of ids, each resolved alike. A rule test fails a key of
 * any request that names an id and is neither listed nor declared ({@see RecordIdsTest}).
 */
final class InputIdNames
{
    /** The pattern every id of a record matches: the form of a public id, {@see PublicId::LENGTH} characters. */
    public const string ID_PATTERN = '/\A[A-Za-z0-9]{'.PublicId::LENGTH.'}\z/';

    /** @var array<string, string> Each key name to the path parameter whose resolver finds its record. */
    private const array NAMES = [
        'areaId' => 'areaId',
        'areaIds' => 'areaId',
        'attendeeIds' => 'personId',
        'categoryIds' => 'categoryId',
        'certificationId' => 'certificationId',
        'certificationIds' => 'certificationId',
        'clientId' => 'clientId',
        'program' => 'programId',
        'programId' => 'programId',
        'disputeId' => 'disputeId',
        'documentId' => 'documentId',
        'documentIds' => 'documentId',
        'earningIds' => 'personEarningId',
        'sessionId' => 'sessionId',
        'registrationId' => 'registrationId',
        'forPersonId' => 'personId',
        'firstTermStartsAfterProgramId' => 'programId',
        'fromSessionId' => 'sessionId',
        'grantedCertificationIds' => 'certificationId',
        'guardianPersonId' => 'guardianPersonId',
        'hardwareId' => 'hardwareId',
        'invoiceIds' => 'invoiceId',
        'itemId' => 'itemId',
        'itemIds' => 'itemId',
        'keepSignInOfPersonId' => 'personId',
        'lists' => 'mailingListId',
        'membershipId' => 'membershipId',
        'mergedPersonId' => 'personId',
        'moveTo' => 'areaId',
        'needsCertifications' => 'certificationId',
        'parentId' => 'areaId',
        'personId' => 'personId',
        'personIds' => 'personId',
        'paymentId' => 'paymentId',
        'planId' => 'planId',
        'pluginId' => 'pluginId',
        'affiliationTypeId' => 'affiliationTypeId',
        'publisherId' => 'publisherId',
        'purchaseId' => 'purchaseId',
        'refresherProgramId' => 'programId',
        'refreshedCertificationIds' => 'certificationId',
        'releaseId' => 'hardwareReleaseId',
        'requiredCertificationIds' => 'certificationId',
        'roleId' => 'roleId',
        'roleIds' => 'roleId',
        'savedViewId' => 'savedViewId',
        'subscribed' => 'mailingListId',
        'toPersonId' => 'personId',
        'toolId' => 'toolId',
        'violationTypeId' => 'violationTypeId',
    ];

    /** @var list<string> The key names listed above that name a list of ids though they do not end in `Ids`. */
    private const array LISTS = ['lists', 'needsCertifications', 'subscribed'];

    /**
     * The path parameter whose resolver finds the record a key names; null for a name not listed.
     *
     * @param  string  $key  The key, its last name alone: `guardianPersonId`.
     */
    public static function parameterOf(string $key): ?string
    {
        return self::NAMES[$key] ?? null;
    }

    /**
     * Whether a listed key names a list of ids.
     *
     * @param  string  $key  The key, its last name alone.
     */
    public static function namesList(string $key): bool
    {
        return str_ends_with($key, 'Ids') || in_array($key, self::LISTS, true);
    }

    /**
     * Every listed key name with its path parameter.
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::NAMES;
    }
}
