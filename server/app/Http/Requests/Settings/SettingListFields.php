<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

/**
 * The filter of the list of settings, which its neighbors read takes too (docs/design.md OPS-16, API-5, ADM-1): only
 * the settings of some keys, with a comma between.
 */
trait SettingListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $key = '[a-z][A-Za-z0-9]*';

        return [
            'key' => ['sometimes', 'string', 'max:2000', 'regex:/^'.$key.'(?:,'.$key.')*$/'],
        ];
    }

    /**
     * The keys asked for, each once, in the order sent; null for every setting.
     *
     * @return ?list<string>
     */
    public function settingKeys(): ?array
    {
        $value = $this->validated('key');

        return is_string($value) ? array_values(array_unique(explode(',', $value))) : null;
    }
}
