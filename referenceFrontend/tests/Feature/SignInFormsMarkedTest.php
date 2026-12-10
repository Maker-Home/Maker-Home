<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Each form that holds or ends a way to sign in, shows a secret once, signs this browser out, or pays is a
 * page of its own and never acts in place (docs/codingStandards.md, Pages: a press acts in place). Ending
 * another browser's sign-in and revoking a personal token act in place through the "are you sure" box
 * (<x-confirm-action>), which is not a form of the view, so they are not named here. The walking test
 * (InPlaceDeclaredTest) accepts any of the marks that make a form a page; this one holds each such form
 * of the sign-in, security and payment views to its own mark, exactly, and to no target, so a mark
 * swapped for another, a mark taken off, or a target added fails here. Every form of those views is
 * named, so a form added to one of them is named here too.
 */
final class SignInFormsMarkedTest extends TestCase
{
    /** @var array<string, array<string, list<string>>> By view, each form by a word of its action, with the marks it carries, in the order written. */
    private const array MARKS = [
        'portal/signInSecurity/show' => [
            'portal.secondFactors.begin' => ['shown-once'],
            'portal.security.passkeys.begin' => ['page'],
            'portal.secondFactors.remove' => ['page'],
            'portal.security.passkeys.remove' => ['page'],
            'portal.secondFactors.makeCodes' => ['shown-once'],
        ],
        'portal/secondFactors/setUp' => [
            'portal.secondFactors.confirm' => ['shown-once'],
        ],
        'portal/security/show' => [
            'portal.security.end' => ['page', 'sign-out'],
            'portal.security.revokeBadgeEnrollment' => ['badge-revoke', 'page'],
            'portal.security.makeToken' => ['shown-once'],
        ],
        'components/confirm-dialog' => [
            '$dialog.sendTo }}" data-mh-page' => ['page'],
            '$dialog.sendTo }}" data-mh-passkey' => ['passkey', 'passkey-options'],
            'confirmLink.request' => ['page'],
        ],
        'portal/store/buy' => [
            'portal.store.buyIt' => ['page'],
            'portal.store.saveMethod' => ['page'],
        ],
    ];

    /** The marks a form's tag may carry that say how the page's scripts send it, and its test name. */
    private const string MARK = '/\sdata-mh-([a-z-]+)(?==|\s|>)/';

    public function test_each_sign_in_and_payment_form_carries_its_own_mark_exactly_and_no_target(): void
    {
        foreach (self::MARKS as $view => $forms) {
            $tags = self::formTags($view);
            $this->assertCount(count($forms), $tags, $view.' draws the forms named here, and no other.');
            foreach ($forms as $action => $marks) {
                $matching = array_values(array_filter($tags, static fn (string $tag): bool => str_contains($tag, $action)));
                $this->assertCount(1, $matching, $view.': one form is '.$action.'.');
                $this->assertSame($marks, self::marksOf($matching[0]), $view.': '.$action.' carries its own mark and no target.');
            }
        }
    }

    public function test_sign_out_everywhere_is_a_box_that_signs_out_and_names_no_target(): void
    {
        $source = (string) file_get_contents(resource_path('views/portal/security/show.blade.php'));

        preg_match_all('/<x-confirm-action id="endAll"(?:[^>"]|"[^"]*")*>/', $source, $boxes);
        $this->assertCount(1, $boxes[0]);
        foreach ($boxes[0] as $box) {
            $this->assertMatchesRegularExpression('/\ssign-out(?=[\s>])/', $box);
            $this->assertDoesNotMatchRegularExpression('/\s:?(?:target|page)=/', $box);
        }
    }

    /**
     * The opening tag of each form of a view, as written, its comments removed and each `->` read as a
     * dot, so a directive's arguments inside the tag never end it.
     *
     * @param  string  $view  The view, from the views' folder, without its extension.
     * @return list<string>
     */
    private static function formTags(string $view): array
    {
        $source = str_replace('->', '.', (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(resource_path('views/'.$view.'.blade.php'))));
        preg_match_all('/<form(?=\s)(?:[^>"]|"[^"]*")*>/', $source, $tags);

        return $tags[0];
    }

    /**
     * The data-mh marks of a tag, but its test name, in the order written.
     *
     * @param  string  $tag  The tag.
     * @return list<string>
     */
    private static function marksOf(string $tag): array
    {
        preg_match_all(self::MARK, $tag, $marks);

        return array_values(array_diff($marks[1], ['testid']));
    }
}
