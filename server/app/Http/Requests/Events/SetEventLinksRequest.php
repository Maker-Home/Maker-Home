<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Enums\Events\EventRange;
use App\Http\Requests\ApiRequest;
use App\Services\Events\EventLinks;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Events\EventLinkInput;
use App\Support\WebUrl;
use Illuminate\Validation\Rule;

/**
 * The input of setting the links an event lists of its own (docs/design.md EVT-11, EVT-15): every link it lists
 * from now, in order, each a title and a URL, and which events of its run.
 */
#[Describes('Every link the event lists from now, in order, twenty at most: none for none. Each replaces what was at its place, and those past the list are removed.', field: 'links')]
#[Describes('What the link is called, one line, as a document\'s title is held.', field: 'links.*.title')]
#[Describes('The web url: http or https, with a host and no user name or password, read as a browser reads it, and kept and answered as the browser writes it in ASCII. Nothing fetches it.', field: 'links.*.url')]
#[Describes('Which events: thisEvent, the default, for the event alone; thisAndFollowing for it and every event of its run that starts after it; allEvents for every event of its run that has not started. Each one\'s links are replaced by those sent, and the caller must be allowed to set the links of every one of them. An event that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for an event of no run.', field: 'range')]
#[Example(['links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/intro-to-welding'], ['title' => 'Safety video', 'url' => 'https://video.example.org/watch/welding-safety']]])]
final class SetEventLinksRequest extends ApiRequest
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
            'links' => ['present', 'list', 'max:'.EventLinks::MOST],
            'links.*' => ['array'],
            'links.*.title' => ['required', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
            'links.*.url' => ['required', 'string', 'min:1', 'max:'.WebUrl::MAX, new WebUrl],
            'range' => ['sometimes', Rule::enum(EventRange::class)],
        ];
    }

    /**
     * Which events; this event alone where it is left out.
     */
    public function range(): EventRange
    {
        return EventRange::from((string) $this->validated('range', EventRange::ThisEvent->value));
    }

    /**
     * The links sent, in their order, each URL as it is kept.
     *
     * @return list<EventLinkInput>
     *
     * @throws \LogicException When it is read before the input was checked.
     */
    public function links(): array
    {
        $links = [];
        foreach ((array) $this->validated('links') as $link) {
            $link = (array) $link;
            $url = WebUrl::read((string) ($link['url'] ?? '')) ?? throw new \LogicException('A URL is read before it is taken.');
            $links[] = new EventLinkInput((string) ($link['title'] ?? ''), $url);
        }

        return $links;
    }
}
