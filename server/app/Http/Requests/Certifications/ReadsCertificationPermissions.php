<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GivenWithin;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\PermissionSetRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of setting a certification's permissions, or of asking what a set would do, reads
 * (docs/design.md PRM-2, PRM-3, PRM-5): a level in each of the eight areas, the permissions apart, and
 * where they reach, all sent whole, by the rules of every set of permissions ({@see PermissionSetRules}).
 * A permission sent twice is carried once.
 */
trait ReadsCertificationPermissions
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'levels' => ['required', 'array'],
            ...PermissionSetRules::levelRules('required'),
            'permissionsApart' => ['present', 'list', 'max:100'],
            'permissionsApart.*' => [Rule::enum(Permission::class)],
            'within' => ['required', Rule::enum(GivenWithin::class)],
        ];
    }

    /**
     * The check that each permission apart stands apart.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['permissionsApart' => function (Validator $validator): void {
            $apart = $this->input('permissionsApart');
            if (! $validator->errors()->isEmpty() || ! is_array($apart)) {
                return;
            }
            foreach (PermissionSetRules::apartAtALevel($apart, 'a certification') as $field => $words) {
                $validator->errors()->add($field, $words);
            }
        }];
    }

    /**
     * The set as sent.
     *
     * @throws \LogicException When it is asked for before the input was checked.
     */
    public function set(): CertificationPermissionSet
    {
        $levels = $this->validated('levels');
        $apart = $this->validated('permissionsApart');
        $within = GivenWithin::tryFrom((string) $this->validated('within'));
        if (! is_array($levels) || ! is_array($apart) || $within === null) {
            throw new \LogicException('A set of permissions is read once the input has been checked.');
        }

        return new CertificationPermissionSet(PermissionSetRules::levelsOf($levels), PermissionSetRules::apartOf($apart), $within);
    }
}
