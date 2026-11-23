<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CertificationSummary;
use App\ApiClient\CredentialAccepts;
use App\ApiClient\PersonRequirement;
use App\ApiClient\Refusal;
use App\ApiClient\RequirementType;

/**
 * What onboarding asks of a person before it grants (docs/design.md MEM-22, CERT-15, ACC-30): the joined list
 * of each certification the step Grant is for, as the server answers it (`listPersonRequirements`), what the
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
     * @param  ApiClient  $api  The API.
     * @param  string  $personId  The person.
     * @param  list<string>  $certificationIds  The certifications, in the order Grant grants them.
     * @return list<PersonRequirement>|Refusal The first refusal of a read.
     */
    public static function of(ApiClient $api, string $personId, array $certificationIds): array|Refusal
    {
        $seen = [];
        $each = [];
        foreach (array_chunk($certificationIds, self::MOST) as $chunk) {
            $read = $api->listPersonRequirements($personId, implode(',', $chunk));
            if ($read instanceof Refusal) {
                return $read;
            }
            foreach ($read->items as $requirement) {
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
     * @param  ApiClient  $api  The API.
     * @param  string  $personId  The person.
     * @param  ?string  $courseId  The course the tool is opened for; null for none.
     * @return array{granted: list<array{id: string, name: string}>, requirements: list<PersonRequirement>}|Refusal
     */
    public static function ofTheTool(ApiClient $api, string $personId, ?string $courseId): array|Refusal
    {
        $read = $api->listPersonRequirements($personId, null, $courseId);
        if ($read instanceof Refusal) {
            return $read;
        }

        return [
            'granted' => array_map(static fn (CertificationSummary $certification): array => ['id' => $certification->id, 'name' => $certification->name], $read->certifications),
            'requirements' => $read->items,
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

        return array_values(array_filter($requirements, static fn (PersonRequirement $requirement): bool => array_intersect(array_map(static fn (CertificationSummary $certification): string => $certification->id, $requirement->certifications), $ids) !== []));
    }

    /**
     * What makes two requirements the same step: the type, and the document of an agreement or what a
     * credential accepts.
     *
     * @param  PersonRequirement  $requirement  The requirement.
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
     *
     * @param  PersonRequirement  $requirement  The requirement.
     */
    public static function type(PersonRequirement $requirement): ?RequirementType
    {
        return $requirement->type instanceof RequirementType ? $requirement->type : RequirementType::tryFrom($requirement->type);
    }

    /**
     * What a credential accepts; null for another type, or a value this frontend does not know.
     *
     * @param  PersonRequirement  $requirement  The requirement.
     */
    public static function accepts(PersonRequirement $requirement): ?CredentialAccepts
    {
        return $requirement->accepts instanceof CredentialAccepts ? $requirement->accepts : (is_string($requirement->accepts) ? CredentialAccepts::tryFrom($requirement->accepts) : null);
    }

    /**
     * The requirement's name, as its step is titled and as Grant names what is still needed: the agreement's
     * title, "ID check", or what the credential accepts: "Access card", "QR badge", "Access card or QR badge".
     *
     * @param  PersonRequirement  $requirement  The requirement.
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
     * @param  list<PersonRequirement>  $requirements  The requirements.
     * @return list<string>
     */
    public static function unmet(array $requirements): array
    {
        return array_values(array_map(self::name(...), array_filter($requirements, static fn (PersonRequirement $requirement): bool => $requirement->met === false)));
    }
}
