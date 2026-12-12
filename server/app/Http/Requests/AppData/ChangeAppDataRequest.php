<?php

declare(strict_types=1);

namespace App\Http\Requests\AppData;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Settings\AnyObject;
use App\Support\Settings\SettingValues;

/**
 * The input of changing what an app keeps about a person (docs/design.md API-27): the properties to
 * change, as a JSON Merge Patch (RFC 7396) of the object kept.
 */
#[Describes('What to change in the object the app keeps, as a JSON Merge Patch (RFC 7396): each property named is set, a property set to null is removed, a property that is an object changes the one kept the same way inside, and every property not named stays. An object left with no properties is removed, and is read as an empty object; a patch with no properties changes nothing. Numbers are kept as JSON numbers of ordinary precision, so an integer past 64 bits may not come back exactly. Text that holds a null character, and a number too large to write, are refused as invalidArgument. The object once changed is at most 8192 bytes as compact JSON; a change that would make it more is refused as invalidArgument, and nothing changes.', field: 'data')]
#[Example(['data' => ['tours' => ['teacherCard' => 2], 'practiceDone' => true]])]
final class ChangeAppDataRequest extends ApiRequest
{
    /** The most bytes the object kept may be once changed, as compact JSON: a field's limit, which an app builds against. */
    public const int MOST_BYTES = 8192;

    /** The field that holds the properties to change. */
    private const string DATA = 'data';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            self::DATA => ['present', new AnyObject($this->asSent(...))],
        ];
    }

    /**
     * The properties to change, as sent, with objects kept apart from lists, so a property keyed by
     * numbers or an empty object is the object it is. Read after validation, which has refused anything
     * but an object.
     */
    public function changes(): \stdClass
    {
        $data = $this->asSent();

        return $data instanceof \stdClass ? $data : new \stdClass;
    }

    /**
     * The data field as the body sent it, decoded with objects as `\stdClass`; null when the body is not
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

        return $body instanceof \stdClass && property_exists($body, self::DATA) ? $body->{self::DATA} : null;
    }

    /**
     * The field whose whole value is the app's own, which may hold blank text.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return [self::DATA];
    }

    /**
     * Whether an input key is one the rules declare; everything inside the data is the app's own.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return str_starts_with($inputKey, self::DATA.'.') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
