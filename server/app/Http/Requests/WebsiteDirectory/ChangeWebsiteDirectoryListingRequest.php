<?php

declare(strict_types=1);

namespace App\Http\Requests\WebsiteDirectory;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\People\ProfileFieldRules;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\WebsiteDirectory\ListingChoices;

/**
 * The input of making a person's choices for the website directory (docs/design.md DIR-1): the whole of
 * them, in place of those they had. What is left out is not shown.
 */
#[Describes('True to be in the website directory, by name, while in good standing or grace.', field: 'listed')]
#[Describes('Whether the photo shows.', field: 'showPhoto')]
#[InputDefault('showPhoto', false)]
#[Describes('Whether certifications show, once they are recorded.', field: 'showCertifications')]
#[InputDefault('showCertifications', false)]
#[Describes('The keys of the fields whose values show, each a field offered in the website directory that the person has a value of; any other is refused as invalidArgument naming it. The person\'s other values are not shown, and left out, none is.', field: 'shownFields')]
#[Example(['listed' => true, 'showPhoto' => true, 'shownFields' => ['skills']])]
final class ChangeWebsiteDirectoryListingRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'listed' => ['required', 'boolean:strict'],
            'showPhoto' => ['sometimes', 'boolean:strict'],
            'showCertifications' => ['sometimes', 'boolean:strict'],
            'shownFields' => ['sometimes', 'list', 'max:'.ProfileFieldRules::MOST_VALUES],
            'shownFields.*' => ['string', 'distinct', ProfileFieldRules::KEY_PATTERN],
        ];
    }

    /**
     * The choices asked for.
     */
    public function choices(): ListingChoices
    {
        $fields = $this->validated('shownFields');

        return new ListingChoices(
            $this->validated('listed') === true,
            $this->validated('showPhoto', InputDefault::of(self::class, 'showPhoto')) === true,
            $this->validated('showCertifications', InputDefault::of(self::class, 'showCertifications')) === true,
            array_values(array_map('strval', is_array($fields) ? $fields : [])),
        );
    }
}
