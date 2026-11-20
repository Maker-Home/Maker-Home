<?php

declare(strict_types=1);

namespace App\Http\Requests\EventListings;

use App\Enums\Events\EventType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting a place's defaults (docs/design.md EVT-38, EVT-1): whether it posts a class and a
 * general event where whoever manages the event chose nothing for it, both sent.
 */
#[Describes('Whether a class is posted to the place where whoever manages it chose nothing for the place.', field: 'class')]
#[Describes('Whether a general event is posted to the place where whoever manages it chose nothing for the place.', field: 'generalEvent')]
#[Example(['class' => true, 'generalEvent' => false])]
final class SetEventPublisherDefaultsRequest extends ApiRequest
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
            EventType::ClassOfCourse->value => ['required', 'boolean:strict'],
            EventType::GeneralEvent->value => ['required', 'boolean:strict'],
        ];
    }

    /**
     * Whether the place posts each type by default, by the type's value.
     *
     * @return array<value-of<EventType>, bool>
     */
    public function defaults(): array
    {
        $defaults = [];
        foreach (EventType::cases() as $type) {
            $defaults[$type->value] = $this->validated($type->value) === true;
        }

        return $defaults;
    }
}
