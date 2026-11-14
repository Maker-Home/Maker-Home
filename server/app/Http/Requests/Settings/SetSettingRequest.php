<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Settings\AnyValue;
use App\Support\Settings\SettingValues;

/**
 * The input of setting a system setting (docs/design.md OPS-16, SEC-4): the new value, whose shape
 * belongs to the setting, and whether to keep it secret.
 *
 * The value is any JSON value, so whatever lies inside it is the value's own and not a field of the
 * request; the store checks it against the setting's declaration. `value` must be sent, but may be
 * empty: an empty text, a list or an object with nothing in it is a value a setting can be given back
 * (Laravel's `required` would refuse those as missing, so the rule is `present`); null is sent and then
 * refused by the store as of no setting's type. `secret` is a JSON true or false and nothing else, so a
 * value meant to be secret is never stored in the clear because the flag came as 1 or "1".
 */
#[Describes('The value. Its shape belongs to the setting, and the server checks it against that setting\'s own definition.', field: 'value')]
#[Describes('True to store the value encrypted. A setting once encrypted stays encrypted on every later change, until it is put back to its default (unsetSetting).', field: 'secret')]
final class SetSettingRequest extends ApiRequest
{
    /** The field that holds the value. */
    private const string VALUE = 'value';

    /** The field that asks for the value to be kept encrypted. */
    private const string SECRET = 'secret';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::VALUE => ['present', new AnyValue],
            self::SECRET => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The new value, as the body sent it, with objects kept apart from lists ({@see SettingValues::tree()}),
     * so an empty object or one keyed by numbers is the object it is (OPS-16). Read after validation,
     * which has refused a body that is not a JSON object with this field.
     *
     * @return string|int|float|bool|array<array-key, mixed>|\stdClass|null
     */
    public function newValue(): string|int|float|bool|array|\stdClass|null
    {
        try {
            $body = SettingValues::tree($this->getContent());
        } catch (\JsonException) {
            return null;
        }
        $value = $body instanceof \stdClass && property_exists($body, self::VALUE) ? $body->{self::VALUE} : null;

        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) || is_array($value) || $value instanceof \stdClass ? $value : null;
    }

    /**
     * Whether the caller asks for the value to be kept encrypted.
     */
    public function keepSecret(): bool
    {
        return $this->validated(self::SECRET) === true;
    }

    /**
     * The field that holds the setting's own value, which may be blank.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return [self::VALUE];
    }

    /**
     * Whether an input key is one the rules declare; everything inside the value is the value's own.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return str_starts_with($inputKey, self::VALUE.'.') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
