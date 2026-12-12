<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GrantedWithin;
use App\Http\Requests\PermissionListFields;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\Permissions\PermissionSetRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What the input of setting a certification's permissions, or of asking what a set would do, reads
 * (docs/design.md PRM-1, PRM-3, PRM-5): the permissions and where they reach, both sent whole, by the rules of
 * every set of permissions ({@see PermissionSetRules}). A permission sent twice is held once.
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
            'permissions' => ['present', 'list', 'max:600'],
            'permissions.*' => PermissionListFields::itemRules(),
            'within' => ['required', Rule::enum(GrantedWithin::class)],
        ];
    }

    /**
     * The check that each permission is one a certification may hold.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['permissions' => function (Validator $validator): void {
            $permissions = $this->input('permissions');
            if (! $validator->errors()->isEmpty() || ! is_array($permissions)) {
                return;
            }
            foreach (PermissionSetRules::builtInSent($permissions, 'a certification') as $field => $words) {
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
        $permissions = $this->validated('permissions');
        $within = GrantedWithin::tryFrom((string) $this->validated('within'));
        if (! is_array($permissions) || $within === null) {
            throw new \LogicException('A set of permissions is read once the input has been checked.');
        }

        return new CertificationPermissionSet(PermissionSetRules::permissionsOf($permissions), $within);
    }
}
