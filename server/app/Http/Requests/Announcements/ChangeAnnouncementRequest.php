<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcements;

use App\Http\Requests\ApiRequest;
use App\Support\Announcements\AnnouncementText;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Documents\DocumentText;
use App\Support\Documents\PlainDocumentText;

/**
 * The input of changing an announcement (docs/design.md MSG-12): its title, its body or both, as the homes
 * show them. Where it was sent is fixed at posting, so nothing else is taken, and what was sent stays sent.
 */
#[MinimumFields(1)]
#[Describes('Only the fields sent are changed. What was sent by email, by text or to a shared place stays as it was sent.')]
#[Describes('What the announcement says in one line.', field: 'title')]
#[Describes(AnnouncementText::MARKS, field: 'body')]
final class ChangeAnnouncementRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:1', 'max:'.AnnouncementText::TITLE_MAX, PlainDocumentText::title()],
            'body' => ['sometimes', 'string', 'min:1', 'max:'.AnnouncementText::BODY_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The new title; null to keep it.
     */
    public function title(): ?string
    {
        $title = $this->validated('title');

        return is_string($title) ? $title : null;
    }

    /**
     * The new body, every line ended by a line feed; null to keep it.
     */
    public function body(): ?string
    {
        $body = $this->validated('body');

        return is_string($body) ? DocumentText::body($body) : null;
    }
}
