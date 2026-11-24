<?php

declare(strict_types=1);

namespace App\Support\Kit;

/**
 * What a control says of itself where the person lacks the permission for it, and is drawn disabled in
 * place of being left out (docs/codingStandards.md, Pages): one sentence, the same on every page, as the
 * menu's entries, the tabs, `<x-permitted-action>` and `admin.shared.field` draw it.
 *
 *     NoPermission::tabs(['admin.classDemand.offers' => 'listTeachingOffers'], $mayCall)
 */
final readonly class NoPermission
{
    /** The sentence a control drawn disabled for want of a permission says. */
    public const string WORDS = 'You do not have permission for this.';

    /**
     * The tabs of a strip the person may not open, each with the sentence, as `<x-tabs :disabled>` takes them.
     *
     * @param  array<string, string>  $operations  Each tab's route name, and the operation its page reads by.
     * @param  \Closure(string): bool  $mayCall  Whether the person may call an operation, by its id.
     * @return array<string, string> Each route the person may not open, with the sentence.
     */
    public static function tabs(array $operations, \Closure $mayCall): array
    {
        $disabled = [];
        foreach ($operations as $route => $operation) {
            if (! $mayCall($operation)) {
                $disabled[$route] = self::WORDS;
            }
        }

        return $disabled;
    }
}
