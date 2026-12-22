<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The API's answers about violations (docs/design.md VIO-1 to VIO-10), shaped as the contract gives them, for the
 * frontend's tests of the violation screens: a type, a violation as an admin who reads violations is given it, a
 * person's tally, and a threshold's setting.
 */
final class ViolationAnswers
{
    /** The version tag every type is given. */
    public const string TYPE_TAG = '"r2b6f0cc904d137be2e1730235f5664094"';

    /** The version tag every violation is given. */
    public const string TAG = '"r7c1f7bd0f66a0e7e5e6a3c2b4d9f8a71"';

    /**
     * A violation type.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $fields  Fields that differ from a type of 1 point, counting 365 days, that tells the person.
     * @return array<string, mixed>
     */
    public static function type(string $word, string $name, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => self::TYPE_TAG, 'name' => $name, 'description' => null, 'points' => 1, 'countsForDays' => 365,
            'personIsTold' => true, 'usualConsequence' => null, 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
            ...$fields,
        ];
    }

    /**
     * A violation, as an admin who reads violations is given it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $personId  Whose it is.
     * @param  array<string, mixed>  $fields  Fields that differ from a counting violation of Unsafe tool use, 1 point, recorded by an admin.
     * @return array<string, mixed>
     */
    public static function violation(string $word, string $personId, array $fields = []): array
    {
        return [
            'id' => A::id($word), 'etag' => self::TAG, 'personId' => $personId,
            'violationType' => ['id' => A::id('unsafe'), 'etag' => self::TYPE_TAG, 'name' => 'Unsafe tool use'],
            'occurredAt' => '2030-01-10T15:00:00Z', 'wordsForPerson' => null, 'status' => 'counting', 'countsUntil' => '2031-01-10T15:00:00Z',
            'withdrawnAt' => null, 'points' => 1, 'personIsTold' => true, 'happened' => 'Ran the table saw with the blade guard off.',
            'consequence' => 'A written warning', 'area' => null, 'tool' => null, 'links' => [],
            'recordedBy' => ['id' => A::id('steward'), 'etag' => '"r0d4f1a2b3c4d5e6f708192a3b4c5d6e7"', 'name' => 'Priya Steward', 'photoUrl' => null],
            'recordedByIntegrationKey' => null, 'recordedAt' => '2030-01-10T16:00:00Z', 'withdrawnBy' => null, 'withdrawnByIntegrationKey' => null,
            'withdrawReason' => null, 'review' => null, 'files' => [],
            ...$fields,
        ];
    }

    /**
     * A person's tally of violations, as their read gives it.
     *
     * @param  int  $counting  How many count.
     * @param  int  $points  Their points.
     * @param  string  $threshold  The threshold reached: none, suspend or end.
     * @return array{counting: int, points: int, threshold: string}
     */
    public static function tally(int $counting, int $points, string $threshold = 'none'): array
    {
        return ['counting' => $counting, 'points' => $points, 'threshold' => $threshold];
    }

    /**
     * A threshold's setting.
     *
     * @param  string  $key  violationSuspendAtPoints or violationEndAtPoints.
     * @param  int  $points  Its value.
     * @return array<string, mixed>
     */
    public static function setting(string $key, int $points): array
    {
        return ['key' => $key, 'etag' => '"r'.substr(md5($key), 0, 32).'"', 'secret' => false, 'isSet' => true, 'type' => 'integer', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $points, 'updatedAt' => A::MOMENT, 'default' => $points];
    }
}
