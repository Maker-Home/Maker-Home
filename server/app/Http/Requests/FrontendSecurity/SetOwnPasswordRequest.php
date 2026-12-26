<?php

declare(strict_types=1);

namespace App\Http\Requests\FrontendSecurity;

use App\Http\Requests\ApiRequest;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\SecretInput;
use Illuminate\Contracts\Validation\Validator;

/**
 * The input of changing one's own password (SEC-20): the new password, a secret. It is
 * judged here, before the reauthentication is looked at, by the one judge of a password chosen, so a password
 * refused uses up no reauthentication.
 */
#[Example(['password' => 'correct horse battery staple'])]
#[SecretInput('password')]
#[Describes('The new password. It has at least the least length the person\'s sign-in security answers and is not one that has been made public; any characters will do.', field: 'password', checkedBeyondRules: true)]
final class SetOwnPasswordRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:'.Passwords::GREATEST_LENGTH],
        ];
    }

    /**
     * The checks the rules cannot state: the new password judged for the person the path names, whose
     * second factor sets its least length.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(Passwords $passwords): array
    {
        return ['password' => function (Validator $validator) use ($passwords): void {
            $person = $this->route('personId');
            $password = $this->input('password');
            if (! $validator->errors()->isEmpty() || ! $person instanceof Person || ! is_string($password)) {
                return;
            }
            $refusal = $passwords->refusalOf($person, $password);
            if ($refusal !== null) {
                $validator->errors()->add('password', $refusal);
            }
        }];
    }

    /**
     * The new password, as typed.
     */
    public function password(): string
    {
        return (string) $this->validated('password');
    }
}
