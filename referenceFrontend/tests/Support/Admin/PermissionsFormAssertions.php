<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * What a test of a form that sets permissions holds it to (docs/design.md PRM-3): every tick box it sends
 * is one single permission, whose value is its key and whose label is that key's words in the catalogue,
 * and which boxes are drawn disabled, with which words.
 */
trait PermissionsFormAssertions
{
    /**
     * Each tick box a form sends under a name, as drawn: its key, its label, whether it is ticked and the
     * words it is drawn disabled with, null where it is not.
     *
     * @param  string  $html  The page.
     * @param  string  $name  The name the boxes are sent under, as a list.
     * @return array<string, array{label: string, checked: bool, withheld: ?string}>
     */
    protected static function permissionBoxes(string $html, string $name = 'permissions'): array
    {
        $boxes = [];
        preg_match_all('/<input type="checkbox"[^>]*\bid="([^"]+)" name="'.preg_quote($name, '/').'\[\]" value="([^"]+)"([^>]*)>/', $html, $inputs, PREG_SET_ORDER);
        foreach ($inputs as [$whole, $id, $key, $rest]) {
            preg_match('/<label[^>]*for="'.preg_quote($id, '/').'">([^<]*)<\/label>/', $html, $label);
            preg_match('/id="'.preg_quote($id, '/').'-words">([^<]*)</', $html, $words);
            $boxes[html_entity_decode($key, ENT_QUOTES)] = [
                'label' => html_entity_decode($label[1] ?? '', ENT_QUOTES),
                'checked' => str_contains($rest, ' checked'),
                'withheld' => str_contains($rest, ' disabled') ? html_entity_decode(trim($words[1] ?? ''), ENT_QUOTES) : null,
            ];
        }

        return $boxes;
    }

    /**
     * Assert that every tick box sent under a name is a single permission of the catalogue, labelled by its
     * key's words, and that there is exactly one for each key given: none twice.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $keys  The keys the form draws.
     * @param  string  $name  The name the boxes are sent under.
     */
    protected static function assertEveryBoxIsAPermissionByItsWords(string $html, array $keys, string $name = 'permissions'): void
    {
        $boxes = self::permissionBoxes($html, $name);
        self::assertNotSame([], $boxes, 'The form draws no tick box.');
        foreach ($boxes as $key => $box) {
            self::assertSame(A::permission($key)['words'], $box['label'], "The box of {$key} is labelled by its words.");
        }
        self::assertEqualsCanonicalizing($keys, array_keys($boxes));
        $drawn = preg_match_all('/<input type="checkbox"[^>]*\bname="'.preg_quote($name, '/').'\[\]"/', $html);
        self::assertSame(count($keys), $drawn, 'Each permission is drawn as one tick box, none twice.');
    }

    /**
     * The keys of every permission a role can be given, All permissions among them: the catalogue's, none
     * built in.
     *
     * @return list<string>
     */
    protected static function givableKeys(): array
    {
        return array_values(array_map(static fn (array $permission): string => (string) $permission['key'], array_filter(A::catalogue(), static fn (array $permission): bool => ($permission['builtIn'] ?? false) !== true)));
    }
}
