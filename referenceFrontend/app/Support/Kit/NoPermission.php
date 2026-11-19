<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\ApiClient\PermissionKey;

/**
 * What a control says of itself where the person lacks the permission for it, and is drawn disabled in
 * place of being left out (docs/codingStandards.md, Pages): one sentence, the same on every page, as the
 * menu's entries, the tabs, `<x-permitted-action>` and `admin.shared.field` draw it.
 *
 *     NoPermission::tabs(['admin.classDemand.offers' => PermissionKey::EventsTeachingOfferView], $holds)
 */
final readonly class NoPermission
{
    /** The sentence a control drawn disabled for want of a permission says. */
    public const string WORDS = 'You do not have permission for this.';

    /**
     * The tabs of a strip the person may not open, each with the sentence, as `<x-tabs :disabled>` takes them.
     *
     * @param  array<string, PermissionKey>  $permissions  Each tab's route name, and the permission its page asks.
     * @param  \Closure(PermissionKey): bool  $holds  Whether the person holds a permission, as the API answers.
     * @return array<string, string> Each route the person may not open, with the sentence.
     */
    public static function tabs(array $permissions, \Closure $holds): array
    {
        $disabled = [];
        foreach ($permissions as $route => $permission) {
            if (! $holds($permission)) {
                $disabled[$route] = self::WORDS;
            }
        }

        return $disabled;
    }
}
