<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the system settings (docs/design.md OPS-16, API-5): only some settings, by their keys, if
 * wanted, and the page. A page that shows a few settings reads them in one call this way.
 */
#[Describes(self::KEY_WORDS, field: 'key')]
#[Filter('key')]
final class ListSettingsRequest extends ApiRequest
{
    use PagedRequest;
    use SettingListFields;

    /** What the filter by key is. */
    public const string KEY_WORDS = 'Only the settings of these keys, with a comma between, as `violationSuspendAtPoints,violationEndAtPoints`. A key no part declares names none. Left out for every setting.';

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
