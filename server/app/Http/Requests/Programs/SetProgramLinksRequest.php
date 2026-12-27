<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Documents\DocumentFields;
use App\Support\Contract\AtMost;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;
use App\Support\Programs\ProgramLinkInput;
use App\Support\WebUrl;

/**
 * The input of setting the links a program lists of its own (EVT-11): every link it lists from
 * now, in order, each a title, a description and a URL.
 */
#[Describes('Every link the program lists from now, in order, a hundred at most: none for none. Each replaces what was at its place, and those past the list are removed.', field: 'links')]
#[Describes('What the link is called, one line, as a document\'s title is held.', field: 'links.*.title')]
#[Describes(DocumentFields::DESCRIPTION_WORDS, field: 'links.*.description')]
#[Describes('The web url: http or https, with a host and no user name or password, read as a browser reads it, and kept and answered as the browser writes it in ASCII. Nothing fetches it.', field: 'links.*.url')]
#[Example(['links' => [['title' => 'Safety video', 'url' => 'https://video.example.org/watch/welding-safety'], ['title' => 'Read before coming', 'url' => 'https://wiki.example.org/welding/before-you-come']]])]
final class SetProgramLinksRequest extends ApiRequest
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
        ];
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
     * @return list<ProgramLinkInput>
     *
     * @throws \LogicException When it is read before the input was checked.
     */
    public function links(): array
    {
        $links = [];
        foreach ((array) $this->validated('links') as $link) {
            $link = (array) $link;
            $url = WebUrl::read((string) ($link['url'] ?? '')) ?? throw new \LogicException('A URL is read before it is taken.');
            $links[] = new ProgramLinkInput((string) ($link['title'] ?? ''), DocumentFields::description($link['description'] ?? null), $url);
        }

        return $links;
    }
}
