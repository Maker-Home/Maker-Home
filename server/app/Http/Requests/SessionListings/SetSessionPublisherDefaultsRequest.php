<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionListings;

use App\Enums\Sessions\ProgramType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting a place's defaults (docs/design.md EVT-38, EVT-1): whether it posts a session of a
 * session and one of a session where whoever manages the session chose nothing for it, both sent.
 */
#[Describes('Whether a session of a class is posted to the place where whoever manages it chose nothing for the place.', field: 'class')]
#[Describes('Whether a session of an event is posted to the place where whoever manages it chose nothing for the place.', field: 'event')]
#[Example(['class' => true, 'event' => false])]
final class SetSessionPublisherDefaultsRequest extends ApiRequest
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
            ProgramType::ClassProgram->value => ['required', 'boolean:strict'],
            ProgramType::EventProgram->value => ['required', 'boolean:strict'],
        ];
    }

    /**
     * Whether the place posts each type by default, by the type's value.
     *
     * @return array<value-of<ProgramType>, bool>
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach (ProgramType::cases() as $type) {
            $defaults[$type->value] = $this->validated($type->value) === true;
        }

        return $defaults;
    }
}
