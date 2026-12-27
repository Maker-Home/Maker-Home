<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Enums\Sessions\SessionRange;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\DocumentFields;
use App\Support\Contract\AtMost;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Sessions\SessionLinkInput;
use App\Support\WebUrl;
use Illuminate\Validation\Rule;

/**
 * The input of setting the links a session lists of its own (EVT-11, EVT-15): every link it lists
 * from now, in order, each a title, a description and a URL, and which sessions of its run.
 */
#[Describes('Every link the session lists from now, in order, a hundred at most: none for none. Each replaces what was at its place, and those past the list are removed.', field: 'links')]
#[Describes('What the link is called, one line, as a document\'s title is held.', field: 'links.*.title')]
#[Describes(DocumentFields::DESCRIPTION_WORDS, field: 'links.*.description')]
#[Describes('The web url: http or https, with a host and no user name or password, read as a browser reads it, and kept and answered as the browser writes it in ASCII. Nothing fetches it.', field: 'links.*.url')]
#[Describes('Which sessions: thisSession, the default, for the session alone; thisAndFollowing for it and every session of its run that starts after it; allSessions for every session of its run that has not started. Each one\'s links are replaced by those sent, and the caller must be allowed to set the links of every one of them. A session that has started, is canceled or holds attendance is left as it is, and one refusal changes none of them. The other two are refused for a session of no run.', field: 'range')]
#[Example(['links' => [['title' => 'Slides', 'url' => 'https://slides.example.org/intro-to-welding'], ['title' => 'Safety video', 'url' => 'https://video.example.org/watch/welding-safety']]])]
final class SetSessionLinksRequest extends ApiRequest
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
            'links' => ['present', 'list', 'max:'.AtMost::MOST_IN_RECORD],
            'links.*' => ['array'],
            'links.*.title' => ['required', 'string', 'min:1', 'max:'.DocumentText::TITLE_MAX, PlainDocumentText::title()],
            'links.*.description' => DocumentFields::descriptionRules(),
            'links.*.url' => ['required', 'string', 'min:1', 'max:'.WebUrl::MAX, new WebUrl],
            'range' => ['sometimes', Rule::enum(SessionRange::class)],
        ];
    }

    /**
     * Which sessions; this session alone where it is left out.
     */
    public function range(): SessionRange
    {
        return SessionRange::from((string) $this->validated('range', SessionRange::ThisSession->value));
    }

    /**
     * A blank description of a link is none, so the links are the caller's own here; a link's title and URL are
     * still refused blank by their rules.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return ['links'];
    }

    /**
     * The links sent, in their order, each URL as it is kept.
     *
     * @return list<SessionLinkInput>
     *
     * @throws \LogicException When it is read before the input was checked.
     */
    public function links(): array
    {
        $links = [];
        foreach ((array) $this->validated('links') as $link) {
            $link = (array) $link;
            $url = WebUrl::read((string) ($link['url'] ?? '')) ?? throw new \LogicException('A URL is read before it is taken.');
            $links[] = new SessionLinkInput((string) ($link['title'] ?? ''), DocumentFields::description($link['description'] ?? null), $url);
        }

        return $links;
    }
}
