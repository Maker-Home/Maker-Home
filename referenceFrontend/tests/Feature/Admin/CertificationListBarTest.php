<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\Lists\ListBar;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Certifications page's list bar (docs/design.md ADM-1, CERT-1), with the client faked: the search,
 * Required to enter and Carries permissions from the start and Requires an ID check under Add filter, with
 * no Views, no Sort and no Export; the search and each filter sent to listCertifications by its name from
 * the address; and Apply redrawing the bar and the results in place.
 */
final class CertificationListBarTest extends AdminScreenTestCase
{
    /** The list's address. */
    private const string LIST = 'http://localhost/admin/certifications';

    public function test_the_bar_offers_the_search_and_the_filters_with_no_views_sort_or_export_and_sends_nothing_unset(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([]));

        $html = (string) $this->get('/admin/certifications')->assertOk()->getContent();

        $this->assertSame([[]], array_column($this->api->callsTo('GET', '/api/v1/certifications'), 'query'));
        $form = self::between($html, '<form method="get" action="'.self::LIST.'"', '</form>');
        $this->assertStringContainsString('data-testid="listSearch"', $form);
        foreach (['requiredToEnter' => 'Required to enter', 'carriesPermissions' => 'Carries permissions'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="mh-pill" >'.$label.'<#s', $form, $label.' is shown from the start.');
        }
        $this->assertLessThan(strpos($form, 'pill-carriesPermissions'), strpos($form, 'pill-requiredToEnter'));
        $this->assertStringContainsString('data-testid="more-requiresIdentityCheck"', self::between($form, 'data-testid="addFilter"', 'data-testid="apply"'));
        foreach (['data-testid="views"', 'data-testid="sort"', 'id="'.ListBar::EXPORT.'"', 'data-testid="clearAll"'] as $none) {
            $this->assertStringNotContainsString($none, $html);
        }
        $this->assertStringContainsString('data-testid="noCertifications"', $html);
    }

    public function test_the_search_and_each_filter_are_sent_by_their_names_from_the_address(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([]));

        $html = (string) $this->get('/admin/certifications?search=laser&requiredToEnter=yes&carriesPermissions=no&requiresIdentityCheck=yes')->assertOk()->getContent();

        $this->assertSame(
            ['search' => 'laser', 'requiredToEnter' => 'true', 'carriesPermissions' => 'false', 'requiresIdentityCheck' => 'true'],
            $this->api->callsTo('GET', '/api/v1/certifications')[0]['query'],
        );
        $this->assertStringContainsString('>Requires an ID check: Yes', self::between($html, 'data-testid="pill-requiresIdentityCheck"', '</details>'));
        $this->assertStringContainsString('data-testid="noCertificationsMatch"', $html);
        $this->assertStringContainsString('href="'.self::LIST.'" data-testid="clearAll"', $html);
    }

    public function test_apply_redraws_the_bar_and_the_results_in_place(): void
    {
        $this->signInHolding(['certifications.certification.view']);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([], 'certificationsNext'));

        $html = (string) $this->get('/admin/certifications?requiredToEnter=yes', InPlace::read(ListBar::TARGET))->assertOk()->getContent();

        $parts = InPlace::parts($html, ListBar::TARGET);
        $this->assertStringContainsString('>Required to enter: Yes', $parts[ListBar::PART]);
        $this->assertStringContainsString('data-testid="noCertificationsMatch"', $parts[ListBar::RESULTS]);
        $this->assertStringContainsString('href="'.self::LIST.'?requiredToEnter=yes&amp;cursor=certificationsNext"', $parts[ListBar::RESULTS], 'The next page keeps the filters.');
    }

    /**
     * The part of a page from one string to the next after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
