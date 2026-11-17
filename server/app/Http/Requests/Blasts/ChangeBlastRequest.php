<?php

declare(strict_types=1);

namespace App\Http\Requests\Blasts;

use App\Http\Requests\ApiRequest;
use App\Support\Blasts\BlastChange;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;

/**
 * The input of changing a draft blast (docs/design.md MSG-4): only the fields sent are changed. A version
 * sent as null is cleared, and the channels, the lists and the shared places are each replaced whole.
 */
#[MinimumFields(1)]
#[Describes('Only the fields sent are changed.')]
#[NamedInput('longVersion', 'blastLongVersionInput')]
#[NamedInput('shortVersion', 'blastShortVersionInput')]
#[NamedInput('sharedPlaces.*', 'sharedPlaceInput')]
#[Describes('What the blast is called, for the admins; no recipient reads it.', field: 'name')]
#[Describes('The channels it goes by, each once, whole.', field: 'channels')]
#[Describes('The subject and body an email carries, plain text, sent as written; null clears it.', field: 'longVersion')]
#[Describes('The subject line, one line that is not blank.', field: 'longVersion.subject')]
#[Describes('The body, plain text.', field: 'longVersion.body')]
#[Describes('The body a text and a post to a shared place carry, plain text, sent as written; null clears it.', field: 'shortVersion')]
#[Describes('The body, plain text.', field: 'shortVersion.body')]
#[Describes('The ids of the mailing lists it goes to, each once, whole. A list that is not on record, or was deleted, is refused with unknownReference.', field: 'lists')]
#[Describes('The shared places a post goes to, whole. A place at no transport that posts to one is refused with unknownReference.', field: 'sharedPlaces')]
#[Describes('The message transport that reaches the place.', field: 'sharedPlaces.*.pluginId')]
#[Describes('The transport\'s own name or id for the place.', field: 'sharedPlaces.*.place')]
final class ChangeBlastRequest extends ApiRequest
{
    use BlastFields;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', ...self::nameRule()],
            ...self::blastRules(),
        ];
    }

    /**
     * What changes.
     */
    public function change(): BlastChange
    {
        $name = $this->validated('name');

        return new BlastChange(
            is_string($name) ? $name : null,
            $this->sent('longVersion'),
            $this->longVersionSent(),
            $this->sent('shortVersion'),
            $this->shortBodySent(),
            $this->channelsSent(),
            $this->listsSent(),
            $this->placesSent(),
        );
    }
}
