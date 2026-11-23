<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * What the server answers of what certifications require of a person (`listPersonRequirements`,
 * docs/design.md CERT-15, ACC-30), as the onboarding tool's tests script it: the list, and each requirement of
 * its three types, from a certification or an area, met or not.
 */
final class RequirementAnswers
{
    /** The orientation's id, as the onboarding tests name it. */
    public const string ORIENTATION = 'orientation';

    /** The area at the top's id. */
    public const string SITE = 'site';

    /**
     * The answer: the person, the certifications read, the orientation alone unless others are named, and each
     * requirement.
     *
     * @param  string  $personId  The person's id.
     * @param  list<array<string, mixed>>  $items  The requirements, in order.
     * @param  ?list<array<string, mixed>>  $certifications  The certifications read, each a summary; null for the orientation alone.
     * @return array<string, mixed>
     */
    public static function list(string $personId, array $items, ?array $certifications = null): array
    {
        return ['person' => ['id' => $personId, 'etag' => self::tag('person'.$personId), 'name' => 'Sam'], 'certifications' => $certifications ?? [self::summary()], 'items' => $items];
    }

    /**
     * The orientation as a summary, as the read names it.
     *
     * @return array<string, mixed>
     */
    public static function summary(): array
    {
        return ['id' => A::id(self::ORIENTATION), 'etag' => '"r748e59a7a8ff484c13e6951266ee7c38"', 'name' => 'Orientation'];
    }

    /**
     * The orientation, as the list of what entering requires answers it.
     *
     * @return array<string, mixed>
     */
    public static function orientation(): array
    {
        return ['id' => A::id(self::ORIENTATION), 'etag' => '"r748e59a7a8ff484c13e6951266ee7c38"', 'name' => 'Orientation', 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * An agreement the person must sign.
     *
     * @param  string  $documentId  The agreement's document id, whole.
     * @param  string  $title  Its title.
     * @param  ?bool  $met  Whether the person is current in it; null where the caller is not shown.
     * @param  bool  $ofArea  Whether an area requires it, the area at the top; else the orientation does.
     * @return array<string, mixed>
     */
    public static function agreement(string $documentId, string $title, ?bool $met, bool $ofArea = true): array
    {
        return self::item('agreement', ['id' => $documentId, 'etag' => self::tag($documentId), 'title' => $title, 'mustBeSigned' => true, 'linkAddress' => null], null, $met, $ofArea);
    }

    /**
     * The ID check.
     *
     * @param  ?bool  $met  Whether a check is on record; null where the caller is not shown.
     * @param  bool  $ofArea  Whether an area requires it; else the orientation does.
     * @return array<string, mixed>
     */
    public static function identityCheck(?bool $met, bool $ofArea = true): array
    {
        return self::item('identityCheck', null, null, $met, $ofArea);
    }

    /**
     * A credential, of the orientation's own.
     *
     * @param  string  $accepts  What it accepts: `accessCard`, `badge` or `either`.
     * @param  ?bool  $met  Whether the person meets it; null where the caller is not shown.
     * @return array<string, mixed>
     */
    public static function credential(string $accepts, ?bool $met): array
    {
        return self::item('credential', null, $accepts, $met, false);
    }

    /**
     * One requirement of the orientation's joined list.
     *
     * @param  string  $type  Its type.
     * @param  ?array<string, mixed>  $document  The agreement's document; null for another type.
     * @param  ?string  $accepts  What a credential accepts; null for another type.
     * @param  ?bool  $met  Whether it is met; null where the caller is not shown.
     * @param  bool  $ofArea  Whether an area requires it.
     * @return array<string, mixed>
     */
    private static function item(string $type, ?array $document, ?string $accepts, ?bool $met, bool $ofArea): array
    {
        $orientation = self::summary();

        return [
            'etag' => self::tag($type.($document['id'] ?? '').($accepts ?? '').($met === null ? 'n' : ($met ? '1' : '0'))),
            'certification' => $orientation,
            'certifications' => [$orientation],
            'type' => $type,
            'document' => $document,
            'accepts' => $accepts,
            'met' => $met,
            'from' => $ofArea ? ['type' => 'area', 'id' => A::id(self::SITE), 'etag' => self::tag('site'), 'name' => 'Sample site'] : ['etag' => '"r925971b1f39bc58ca596916c5f7f961a"', 'type' => 'certification', ...$orientation],
        ];
    }

    /**
     * A version tag made from a name.
     *
     * @param  string  $of  The name.
     */
    private static function tag(string $of): string
    {
        return '"r'.md5($of).'"';
    }
}
