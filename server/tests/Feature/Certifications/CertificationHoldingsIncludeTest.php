<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Enums\Catalogue\Permission;

/**
 * Who holds a certification comes with its read (docs/design.md API-25, R577, CERT-6): the include `holdings` is
 * the first page of the list of holdings kept to the certification, as that list answers it, under the list's
 * permission, and is left out of everything for a caller without it.
 */
final class CertificationHoldingsIncludeTest extends CertificationsTestCase
{
    public function test_the_holdings_are_the_lists_first_page_for_the_certification_and_left_out_without_its_permission(): void
    {
        $keeper = $this->keeper();
        $certificationId = $this->certification($keeper['headers']);
        $this->certification($keeper['headers']);
        $this->grant($keeper['headers'], $this->people->person(), $certificationId)->assertStatus(200);
        $this->grant($keeper['headers'], $this->people->person(), $certificationId)->assertStatus(200);
        $reader = $this->callers->admin();
        $this->grantPermissions($reader['person'], [Permission::CertificationsCertificationView]);

        $read = $this->callOperation('GET', '/api/v1/certifications/'.$certificationId.'?include=holdings', headers: $keeper['headers'])->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/certificationHoldings?certificationId='.$certificationId.'&returnTotalSize=true', headers: $keeper['headers'])->assertStatus(200);
        $without = $this->callOperation('GET', '/api/v1/certifications/'.$certificationId.'?include=holdings', headers: $reader['headers'])->assertStatus(200);

        $this->assertSame(['holdings'], $read->json('includable'));
        $this->assertCount(2, (array) $read->json('included.holdings.items'));
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$read->json('included.holdings.items'), $read->json('included.holdings.nextCursor'), $read->json('included.holdings.totalSize')], 'The holdings are their list\'s first page, kept to the certification.');
        $this->assertSame([[], [], []], [$without->json('includable'), (array) $without->json('included'), $without->json('includeWaiting')], 'A role that reads certifications alone is offered none.');
    }
}
