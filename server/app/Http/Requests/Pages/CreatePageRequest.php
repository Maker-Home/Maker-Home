<?php

declare(strict_types=1);

namespace App\Http\Requests\Pages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Pages\PageText;
use App\Support\Pages\PageWriting;
use Illuminate\Validation\Validator;

/**
 * The input of making a page (docs/design.md CNT-1): its title, its body and who it is for.
 */
#[Describes('What the page is called, one line.', field: 'title', checkedBeyondRules: true)]
#[Describes('The page\'s text: plain text with marks (headings, lists, emphasis, links, and a picture or a file named by its id), which a client draws as markup of its own; everything else, markup included, is kept and shown as the text it is. A tab and a line\'s end are the only control characters taken, and every line\'s end is kept as a line feed.', field: 'body')]
#[Describes('Who the page is shown to: a set of people, or null for everyone, who read it at its public address.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan or the role in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
#[Example(['title' => 'Workshop rules', 'body' => "# Before you start\n\n- Sign in at the desk.", 'audience' => ['set' => 'goodStandingOrGrace']])]
final class CreatePageRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return PageFields::rules(true);
    }

    /**
     * The checks the rules cannot state.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return PageFields::after($this);
    }

    /**
     * The page asked for, its body with every line ended by a line feed.
     */
    public function writing(): PageWriting
    {
        return new PageWriting((string) $this->validated('title'), PageText::body((string) $this->validated('body')), PageFields::audience($this));
    }
}
