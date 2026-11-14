<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Notifications\SharedPlace;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The input of changing a notification (docs/design.md NTF-1, SLK-5): its wording on one or more
 * channels, and its shared places, sent whole. Only what is sent is changed, and something must be.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('wording.*', 'notificationWordingInput')]
#[NamedInput('sharedPlaces.*', 'sharedPlaceInput')]
#[Describes('The subject line, on a channel that has one.', field: 'wording.*.subject')]
#[Describes('The message transport that reaches the place.', field: 'sharedPlaces.*.providerId')]
#[Describes('The transport\'s own name or id for the place.', field: 'sharedPlaces.*.place')]
final class ChangeNotificationRequest extends ApiRequest
{
    use ReadsWording;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'wording' => ['sometimes', 'list', 'max:10'],
            'wording.*' => ['array'],
            ...self::wordingRules('wording.*', 'required'),
            'sharedPlaces' => ['sometimes', 'list', 'max:10'],
            'sharedPlaces.*' => ['array'],
            'sharedPlaces.*.providerId' => ['required', 'string', 'regex:/^[A-Za-z0-9]{22,64}$/'],
            'sharedPlaces.*.place' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The wording sent; null when none was.
     *
     * @return ?list<Wording>
     */
    public function wordings(): ?array
    {
        $wordings = $this->validated('wording');

        return is_array($wordings) ? array_values(array_map(static fn (mixed $wording): Wording => self::wordingOf((array) $wording), $wordings)) : null;
    }

    /**
     * The shared places sent; null when none were.
     *
     * @return ?list<SharedPlace>
     *
     * @throws \LogicException When a provider id passed the rules and is not an id, which the rules prevent.
     */
    public function sharedPlaces(): ?array
    {
        $places = $this->validated('sharedPlaces');
        if (! is_array($places)) {
            return null;
        }
        $read = [];
        foreach ($places as $place) {
            $place = (array) $place;
            $providerId = PublicId::fromText((string) $place['providerId']);
            if ($providerId instanceof Refusal) {
                throw new \LogicException('A shared place\'s provider id is checked by the rules.');
            }
            $read[] = new SharedPlace($providerId, (string) $place['place']);
        }

        return $read;
    }
}
