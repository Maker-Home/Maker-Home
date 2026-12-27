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
 * Looking a presented key up does the same work, counted in comparisons, whether or not its short id names a key
 * (API-22, SEC-10).
 */
final class KeySecretComparisonsTest extends IntegrationKeysTestCase
{
    public function test_a_short_id_that_names_no_key_does_the_same_work_as_one_that_does(): void
    {
        $comparisons = new CountingSecretCheck;
        $this->swap(KeySecretCheck::class, $comparisons);
        $this->app->forgetInstance(IntegrationKeyService::class);
        $keys = $this->app->make(IntegrationKeyService::class);
        $made = $keys->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next());
        $text = $made->text;
        $unknownShortId = KeyText::PREFIX.$this->unusedShortId($text->shortId).'_'.$text->secret;

        $work = [];
        foreach (['right key' => $text->text(), 'wrong secret' => KeyText::PREFIX.$text->shortId.'_'.strrev($text->secret), 'no such short id' => $unknownShortId] as $case => $presented) {
            $comparisons->comparedLengths = [];
            $found = $keys->liveKeyOf($presented);
            $work[$case] = ['found' => $found?->id, 'comparisons' => $comparisons->comparedLengths];
        }
        $comparisons->comparedLengths = [];
        $keys->liveKeyOf(substr($text->text(), 0, -1));

        $this->assertSame(['found' => $made->key->id, 'comparisons' => [64]], ApiTestCase::withoutTags($work['right key']));
        $this->assertSame(['found' => null, 'comparisons' => [64]], ApiTestCase::withoutTags($work['wrong secret']));
        $this->assertSame(['found' => null, 'comparisons' => [64]], ApiTestCase::withoutTags($work['no such short id']));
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
