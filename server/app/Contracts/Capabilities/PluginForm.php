<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;

/**
 * A section of a form on a plugin's page (INT-6): its fields, declared as settings are, and the one
 * action its Save sends, with the values by field key.
 */
final readonly class PluginForm
{
    /** The most fields a form has. */
    public const int MOST_FIELDS = 20;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  list<PluginField>  $fields  Its fields, in order, at least one.
     * @param  PluginAction  $action  What its Save sends, which opens nothing.
     * @param  ?string  $title  Its heading; null for none.
     * @param  Permission  $permission  The permission that shows it.
     *
     * @throws PluginNonsense When a limit is broken, two fields share a key, or its action opens a section.
     */
    public function __construct(
        public string $key,
        public array $fields,
        public PluginAction $action,
        public ?string $title = null,
        public Permission $permission = Permission::SystemPluginSettingView,
    ) {
        PluginPageLimits::requireKey($key, 'section');
        PluginPageLimits::requireOptionalWords($title, PluginPageLimits::TITLE_MAX_LENGTH, 'section\'s title');
        if ($fields === [] || count($fields) > self::MOST_FIELDS) {
            throw new PluginNonsense('A form has from 1 to '.self::MOST_FIELDS.' fields.');
        }
        $keys = [];
        foreach ($fields as $field) {
            if (isset($keys[$field->key])) {
                throw new PluginNonsense('A form\'s fields each have a key of their own.');
            }
            $keys[$field->key] = true;
        }
        if ($action->opens !== null) {
            throw new PluginNonsense('A form\'s action sends it and opens nothing.');
        }
    }

    /** Its field of a key, or null for none. */
    public function findField(string $key): ?PluginField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }
}
