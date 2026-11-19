<?php

declare(strict_types=1);

namespace App\Http\Requests\SignIn;

use App\Enums\Catalogue\TokenScope;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a personal token (docs/design.md API-18): a name to tell it from others, and what it
 * may do: everything the person can do, which is what it does when nothing is sent, or entries of the choice
 * (`x-catalogues.scopes`). Beyond the rules, everything stands alone. Whether the person could use each entry
 * now is the operation's to answer. Its end is fixed and not chosen.
 */
#[Describes('A name to tell this token from others.', field: 'name')]
#[Describes('What the token may do: everything you can do, alone, which is what it does when this is left out; or one entry or more for reading or for changing an area, and for your admin work. An entry you could not use now is refused with permissionNotHeld. Set when the token is made and never changed.', field: 'scopes', checkedBeyondRules: true)]
#[Example(['name' => 'Calendar script', 'scopes' => ['eventsRead']])]
final class MakePersonalTokenRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'scopes' => ['sometimes', 'list', 'min:1', 'max:'.(count(self::choosable()) - 1)],
            'scopes.*' => ['distinct', Rule::in(array_map(static fn (TokenScope $scope): string => $scope->value, self::choosable()))],
        ];
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['scopes' => function (Validator $validator): void {
            $sent = $this->input('scopes');
            if ($validator->errors()->isEmpty() && is_array($sent) && count($sent) > 1 && in_array(TokenScope::Everything->value, $sent, true)) {
                $validator->errors()->add('scopes', 'Everything you can do stands alone.');
            }
        }];
    }

    /**
     * The name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * What was chosen, each once, in the order sent; null where nothing was sent.
     *
     * @return ?list<TokenScope>
     */
    public function scopes(): ?array
    {
        $sent = $this->validated('scopes');
        if (! is_array($sent)) {
            return null;
        }

        return array_values(array_filter(array_map(static fn (mixed $value): ?TokenScope => is_string($value) ? TokenScope::tryFrom($value) : null, $sent)));
    }

    /**
     * What may be chosen: everything, and the entries of the choice.
     *
     * @return list<TokenScope>
     */
    private static function choosable(): array
    {
        return array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope === TokenScope::Everything || $scope->isChoice()));
    }
}
