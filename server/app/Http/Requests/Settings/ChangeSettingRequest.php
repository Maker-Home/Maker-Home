<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NotARecord;
use App\Support\Settings\AnyObject;
use App\Support\Settings\SettingValues;

/**
 * The input of changing a structured setting in place (OPS-16): the parts to change, as
 * an object whose properties belong to the setting. A part set to null is removed.
 */
#[Example(['patch' => ['monday' => null]])]
#[NotARecord('patch', 'The parts are the setting\'s own structure, which its declaration checks: a key named like an id field is a value of that structure and names no record here.')]
#[Describes('The parts of the structured value to change. A property set to null is removed. The rest of the value is left as it is. The server checks the result against that setting\'s own definition.', field: 'patch')]
final class ChangeSettingRequest extends ApiRequest
{
    /** The field that holds the parts to change. */
    private const string PATCH = 'patch';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::PATCH => ['required', new AnyObject($this->asSent(...))],
        ];
    }

    /**
     * The parts to change, as sent, with objects kept apart from lists, so a part keyed by numbers or an
     * empty object is changed as the object it is. Read after validation, which has refused anything but
     * an object.
     */
    public function changes(): \stdClass
    {
        $patch = $this->asSent();

        return $patch instanceof \stdClass ? $patch : new \stdClass;
    }

    /**
     * The patch field as the body sent it, decoded with objects as `\stdClass`; null when the body is not
     * a JSON object or has no such field.
     *
     * @return scalar|array<array-key, mixed>|\stdClass|null
     */
    private function asSent(): mixed
    {
        try {
            $body = SettingValues::tree($this->getContent());
        } catch (\JsonException) {
            return null;
        }

        return $body instanceof \stdClass && property_exists($body, self::PATCH) ? $body->{self::PATCH} : null;
    }

    /**
     * The field that holds the setting's own value, which may be blank.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return [self::PATCH];
    }

    /**
     * Whether an input key is one the rules declare; everything inside the patch is the setting's own.
     *
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return str_starts_with($inputKey, self::PATCH.'.') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
