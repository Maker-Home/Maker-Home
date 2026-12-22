<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of reading where a setting stands in the list of settings (docs/design.md ADM-1, OPS-16): the list's
 * own filter.
 */
#[Describes(ListSettingsRequest::KEY_WORDS, field: 'key')]
#[Filter('key')]
final class ReadSettingNeighborsRequest extends ApiRequest
{
    use SettingListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
