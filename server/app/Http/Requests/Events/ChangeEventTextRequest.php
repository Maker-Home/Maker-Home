<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Events\EventInput;

/**
 * The input of changing the text about a general event (docs/design.md EVT-11): its description, checked
 * as a change of the event checks it, and nothing else of the event.
 */
#[Describes('What the event is, whole, in place of what it said. '.DocumentText::DESCRIPTION_MARKDOWN.' A class is never sent it: a class\'s description is its course\'s, changed with changeCourseText, and that is refused with setOnTheCourse.', field: 'description')]
#[Example(['description' => 'Bring closed-toe shoes and wear clothes that can get dusty. Every tool and material is provided.'])]
final class ChangeEventTextRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'description' => ['required', 'string', 'max:'.EventFields::DESCRIPTION_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The text sent, as a change of the event's facts that sends the description alone.
     */
    public function getDetails(): EventInput
    {
        return new EventInput(sent: ['description'], description: DocumentText::body((string) $this->validated('description')));
    }
}
