<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareKind;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Hardware\HardwareFields;
use Illuminate\Validation\Rule;

/**
 * The input of adding a piece of hardware (docs/design.md D38, R586): what it is called, and its type.
 * It has no location until it is given one.
 */
#[Describes('What the hardware is called, as people there know it.', field: 'name')]
#[Describes('Its type, which says what its key may do and where it may be located. It is not changed afterwards.', field: 'kind')]
#[Example(['name' => 'Laser 1', 'kind' => 'reader'])]
final class AddHardwareRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:'.HardwareFields::NAME_LENGTH],
            'kind' => ['required', Rule::enum(HardwareKind::class)],
        ];
    }

    /**
     * The name, as sent.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The kind.
     */
    public function kind(): HardwareKind
    {
        return HardwareKind::from((string) $this->validated('kind'));
    }
}
