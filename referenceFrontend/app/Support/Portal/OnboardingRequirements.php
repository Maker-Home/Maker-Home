<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\CredentialAccepts;
use App\ApiClient\PendingCall;
use App\ApiClient\PersonRequirement;
use App\ApiClient\PersonRequirementList;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\RequirementType;
use App\Support\Api\WholeList;

/**
 * What onboarding asks of a person before it grants (MEM-22, CERT-15, ACC-30): the joined list
 * of each certification the step Grant is for, as the server lists it (`listPersonRequirements`), what the
 * areas that mark it as required require first and then its own, each list in its order. A requirement two
 * certifications share, such as an agreement the area above both requires, is one step: an agreement by its
 * document, the ID check once, and a credential by what it accepts. Whether each is met is the server's
 * answer; the page judges nothing of it.
 */
final readonly class OnboardingRequirements
{
    /** The most certifications one read names; more are read ten at a time. */
    public const int MOST = 10;

    /** The step of the ID check, by its name. */
    public const string ID_CHECK = 'ID check';

    /**
     * The requirements of some certifications, each once, in the order the server answers them.
     *
     * @param  string  $personId  The person.
     * @param  list<string>  $certificationIds  The certifications, in the order Grant grants them.
     * @return list<PersonRequirement>|Refusal The first refusal of a read.
     */
    public static function of(ApiPool $pool, string $personId, array $certificationIds): array|Refusal
    {
        $seen = [];
        $each = [];
        foreach (array_chunk($certificationIds, self::MOST) as $chunk) {
            $named = implode(',', $chunk);
            $read = WholeList::every($pool->listPersonRequirements($personId, $named), static fn (string $cursor): PendingCall => $pool->listPersonRequirements($personId, $named, cursor: $cursor), static fn (PersonRequirementList $page): array => [$page->items, $page->nextCursor]);
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read as $requirement) {
                $identity = self::identity($requirement);
                if (! isset($seen[$identity])) {
                    $seen[$identity] = true;
                    $each[] = $requirement;
                }
            }
        }

        return $each;
    }

    /**
     * The onboarding tool's read, which names no certification: the certifications it grants, each by id and
     * name in its order, and their requirements, each once.
     *
     * @param  string  $personId  The person.
     * @param  ?string  $programId  The program the tool is opened for; null for none.
     * @return array{granted: list<array{id: string, name: string}>, requirements: list<PersonRequirement>}|Refusal
     */
    public static function ofTheTool(ApiPool $pool, string $personId, ?string $programId): array|Refusal
    {
        $first = $pool->listPersonRequirements($personId, null, $programId);
        $read = $first->answer();
        if ($read instanceof Refusal) {
            return $read;
        }
        $requirements = WholeList::every($first, static fn (string $cursor): PendingCall => $pool->listPersonRequirements($personId, null, $programId, $cursor), static fn (PersonRequirementList $page): array => [$page->items, $page->nextCursor]);
        if ($requirements instanceof Refusal) {
            return $requirements;
        }

        return [
            'granted' => array_map(static fn (Reference $certification): array => ['id' => $certification->id, 'name' => $certification->name], $read->certifications),
            'requirements' => $requirements,
        ];
    }

    /**
     * Of the tool's requirements, those of the certifications still to grant, where any is: a requirement of a
     * certification the person already holds alone is not asked again. All of them where none is left.
     *
     * @param  list<PersonRequirement>  $requirements  The requirements, each once.
     * @param  list<array{id: string, name: string}>  $left  The certifications still to grant.
     * @return list<PersonRequirement>
     */
    public static function forStillToGrant(array $requirements, array $left): array
    {
        if ($left === []) {
            return $requirements;
        }
        $ids = array_column($left, 'id');

        return array_values(array_filter($requirements, static fn (PersonRequirement $requirement): bool => array_intersect(array_map(static fn (Reference $certification): string => $certification->id, $requirement->certifications), $ids) !== []));
    }

    /**
     * What makes two requirements the same step: the type, and the document of an agreement or what a
     * credential accepts.
     */
    public static function identity(PersonRequirement $requirement): string
    {
        return match (self::type($requirement)) {
            RequirementType::Agreement => 'agreement:'.($requirement->document->id ?? ''),
            RequirementType::Credential => 'credential:'.(self::accepts($requirement)->value ?? ''),
            default => 'identityCheck',
        };
    }

    /**
     * The requirement's type; null for one this frontend does not know.
     */
    public static function type(PersonRequirement $requirement): ?RequirementType
    {
        return $requirement->type instanceof RequirementType ? $requirement->type : RequirementType::tryFrom($requirement->type);
    }

    /**
     * What a credential accepts; null for another type, or a value this frontend does not know.
     */
    public static function accepts(PersonRequirement $requirement): ?CredentialAccepts
    {
        return $requirement->accepts instanceof CredentialAccepts ? $requirement->accepts : (is_string($requirement->accepts) ? CredentialAccepts::tryFrom($requirement->accepts) : null);
    }

    /**
     * The requirement's name, as its step is titled and as Grant names what is still needed: the agreement's
     * title, "ID check", or what the credential accepts: "Access card", "QR badge", "Access card or QR badge".
     */
    public static function name(PersonRequirement $requirement): string
    {
        return match (self::type($requirement)) {
            RequirementType::Agreement => $requirement->document->title ?? 'Agreement',
            RequirementType::IdentityCheck => self::ID_CHECK,
            RequirementType::Credential => match (self::accepts($requirement)) {
                CredentialAccepts::AccessCard => 'Access card',
                CredentialAccepts::Badge => 'QR badge',
                default => 'Access card or QR badge',
            },
            null => 'Requirement',
        };
    }

    /**
     * The names of those the server says are not met, in order; one whose state the caller is not shown is not
     * named.
     *
     * @param  list<PersonRequirement>  $requirements
     * @return list<string>
     */
    public static function unmet(array $requirements): array
    {
        return array_values(array_map(self::name(...), array_filter($requirements, static fn (PersonRequirement $requirement): bool => $requirement->met === false)));
    }
}
