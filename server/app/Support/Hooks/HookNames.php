<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Enums\Catalogue\HookName;

/**
 * The hooks a subscription's input chose, as typed values: each once, in the order sent.
 */
final class HookNames
{
    /**
     * The hooks of a validated list of names.
     *
     * @param  array<array-key, mixed>  $names  The validated `hooks` field: a list of hook names.
     * @return list<HookName>
     */
    public static function of(array $names): array
    {
        $hooks = [];
        foreach ($names as $name) {
            $hook = is_string($name) ? HookName::tryFrom($name) : null;
            if ($hook !== null && ! in_array($hook, $hooks, true)) {
                $hooks[] = $hook;
            }
        }

        return $hooks;
    }
}
