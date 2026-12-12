<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryClosure;
use App\Services\Recovery\RecoveryClosures;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person's cases kept to standings (docs/design.md PAY-22, POR-6), as the portal's banner reads them:
 * one standing, several, none for every case, each page whole with the cases between skipped and its
 * cursor carried with the standings, a standing the list does not know refused, and another person's
 * cases still refused as an id that names nobody is.
 */
final class PersonRecoveryCasesStandingTest extends RecoveryTestCase
{
    public function test_a_person_s_cases_are_kept_to_the_standings_asked_in_whole_pages_and_another_s_are_refused(): void
    {
        [$payer, $own] = $this->signedIn();
        $withAdmins = $this->caseOf($payer, 'tryAgainLater');
        $this->travel(7)->days();
        $ended = $this->caseOf($payer, 'tryAgainLater');
        $closures = $this->app->make(RecoveryClosures::class);
        $admin = $this->people->person();
        $this->assertInstanceOf(RecoveryClosure::class, DB::transaction(static fn (): mixed => $closures->close($ended, ActedBy::person($admin), 'Settled in person.')));
        ['invoice' => $paid, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $recovered = $this->openCase($paid, $charge);
        $this->ledgerRows->pay($paid);
        $retrying = $this->caseOf($payer, 'tryAgainLater');
        [, $other] = $this->signedIn();
        $path = '/api/v1/people/'.$payer->public_id.'/recoveryCases';

        $this->assertSame([$retrying->public_id], $this->idsOf($this->list($path.'?standing=retrying', $own)));
        $this->assertSame([$retrying->public_id, $withAdmins->public_id], $this->idsOf($this->list($path.'?standing=retrying,waitingOnMember,withAdmins', $own)), 'The open ones, the newest first.');
        $this->assertSame([$retrying->public_id, $recovered->public_id, $ended->public_id, $withAdmins->public_id], $this->idsOf($this->list($path, $own)), 'With no standing, every case.');
        $first = $this->list($path.'?standing=retrying,withAdmins,ended&limit=2', $own);
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->list($path.'?standing=retrying,withAdmins,ended&limit=2&cursor='.$cursor, $own);

        $this->assertSame([$retrying->public_id, $ended->public_id], $this->idsOf($first), 'The page is whole, the recovered case between skipped.');
        $this->assertSame([$withAdmins->public_id], $this->idsOf($second));
        $this->assertNull($second->json('nextCursor'));
        $hidden = $this->callOperation('GET', $path.'?standing=retrying', headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/recoveryCases?standing=retrying', headers: $other)->assertStatus(403);
        $this->assertSame($unknown->getContent(), $hidden->getContent(), 'Another person\'s cases are refused as an id that names nobody is.');
        $this->callOperation('GET', $path.'?standing=open', headers: $own)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    /**
     * A case opened for a new thing of a payer, whose charge ended as a word chooses.
     *
     * @param  Person  $payer  The payer.
     * @param  string  $word  How the charge ended.
     */
    private function caseOf(Person $payer, string $word): RecoveryCase
    {
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, $word);

        return $this->openCase($invoice, $charge);
    }

    /**
     * One page of a person's cases, read by a caller, answered and not to be stored.
     *
     * @param  string  $uri  The path with its query.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function list(string $uri, array $headers): TestResponse
    {
        return $this->callOperation('GET', $uri, headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
    }

    /**
     * The ids of a page's cases, in its order.
     *
     * @param  TestResponse<Response>  $response  The page.
     * @return list<string>
     */
    private function idsOf(TestResponse $response): array
    {
        $items = $response->json('items');
        $this->assertIsArray($items);

        return array_values(array_map(static fn (mixed $item): string => is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : '', $items));
    }
}
