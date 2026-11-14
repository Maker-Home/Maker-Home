<?php

declare(strict_types=1);

namespace App\Http\Requests\Pages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Pages\PageChange;
use App\Support\Pages\PageText;
use Illuminate\Validation\Validator;

/**
 * The input of changing a page (docs/design.md CNT-1, CNT-4): only the fields sent are changed, and a
 * change that sends none is refused. The page as it is after the change is kept as a new version.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed; the page after the change is kept as its next version.')]
#[Describes('What the page is called, one line; a page always has a title.', field: 'title', checkedBeyondRules: true)]
#[Describes('The page\'s text, whole: plain text with marks, kept and shown as written, every line\'s end kept as a line feed.', field: 'body')]
#[Describes('Who the page is shown to from now: a set of people, or null for everyone.', field: 'audience', checkedBeyondRules: true)]
#[Describes('The set of people. A set that is no part\'s is refused with unknownReference.', field: 'audience.set')]
#[Describes('The id of the plan or the role in use the set names, sent exactly for a set that names one; one not on record is refused with unknownReference.', field: 'audience.recordId')]
final class ChangePageRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return PageFields::rules(false);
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
     * The change asked for.
     */
    public function change(): PageChange
    {
        $title = $this->validated('title');
        $body = $this->validated('body');
        $setsAudience = array_key_exists('audience', $this->validated());

        return new PageChange(
            title: is_string($title) ? $title : null,
            body: is_string($body) ? PageText::body($body) : null,
            setsAudience: $setsAudience,
            audience: $setsAudience ? PageFields::audience($this) : null,
        );
    }
}
