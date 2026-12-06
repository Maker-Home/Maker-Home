<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\IntegrationKeys\KeySecretCheck;
use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\IntegrationKeys\KeyText;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\IntegrationKeys\CountingSecretCheck;

/**
 * Looking a presented key up does the same work whether or not its short id names a key (docs/design.md
 * API-22, SEC-10): the same queries, and one comparison of the secret against a hash of the same length, for a
 * short id that names no key as for a right key and for a wrong secret behind a right short id. Counted,
 * not timed, so the test holds on any machine. A text not of a key's shape is no key and compares nothing.
 */
final class KeySecretComparisonsTest extends IntegrationKeysTestCase
{
    public function test_a_short_id_that_names_no_key_does_the_same_work_as_one_that_does(): void
    {
        $comparisons = new CountingSecretCheck;
        $this->app->instance(KeySecretCheck::class, $comparisons);
        $this->app->forgetInstance(IntegrationKeyService::class);
        $keys = $this->app->make(IntegrationKeyService::class);
        $made = $keys->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next());
        $text = $made->text;
        $unknownShortId = KeyText::PREFIX.$this->unusedShortId($text->shortId).'_'.$text->secret;

        $work = [];
        foreach (['right key' => $text->text(), 'wrong secret' => KeyText::PREFIX.$text->shortId.'_'.strrev($text->secret), 'no such short id' => $unknownShortId] as $case => $presented) {
            $comparisons->comparedLengths = [];
            DB::flushQueryLog();
            DB::enableQueryLog();
            $found = $keys->liveKeyOf($presented);
            DB::disableQueryLog();
            $work[$case] = ['found' => $found?->id, 'queries' => count(DB::getQueryLog()), 'comparisons' => $comparisons->comparedLengths];
        }
        $comparisons->comparedLengths = [];
        $keys->liveKeyOf(substr($text->text(), 0, -1));

        $queries = $work['right key']['queries'];
        $this->assertGreaterThan(0, $queries, 'A right key is looked up.');
        $this->assertSame(['found' => $made->key->id, 'queries' => $queries, 'comparisons' => [64]], ApiTestCase::withoutTags($work['right key']));
        $this->assertSame(['found' => null, 'queries' => $queries, 'comparisons' => [64]], ApiTestCase::withoutTags($work['wrong secret']));
        $this->assertSame(['found' => null, 'queries' => $queries, 'comparisons' => [64]], ApiTestCase::withoutTags($work['no such short id']));
        $this->assertSame([], $comparisons->comparedLengths, 'A text not of a key\'s shape is refused before any lookup.');
    }

    /**
     * A short id of the right shape that names no key: the key's own, reversed, or changed in its first
     * character when that names one too.
     *
     * @param  string  $shortId  A key's short id.
     */
    private function unusedShortId(string $shortId): string
    {
        $candidate = strrev($shortId);
        while (DB::table('integration_keys')->where('short_code', $candidate)->exists()) {
            $candidate = ($candidate[0] === 'a' ? 'b' : 'a').substr($candidate, 1);
        }

        return $candidate;
    }
}
