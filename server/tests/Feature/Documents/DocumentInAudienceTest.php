<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Memberships\Membership;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * Whether the caller is in a document's audience (docs/design.md CNT-2), as the list and the read answer it in
 * `yours.inAudience`: by the audience alone, whatever else the caller may read. An admin who reads every
 * document and is outside its set is told false, a member in the set true, and anyone true of a document for
 * everyone.
 */
final class DocumentInAudienceTest extends DocumentsTestCase
{
    public function test_the_list_and_the_read_say_whether_the_caller_is_in_the_audience_by_the_audience_alone(): void
    {
        $plan = $this->fixture->plan();
        $forPlan = $this->documents->document(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id));
        $forEveryone = $this->documents->document();
        $asMember = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan))[1];
        $asAdmin = $this->signedIn([Permission::MessagesDocumentView])[1];

        $expected = [
            'admin' => [$asAdmin, [$forPlan->public_id => false, $forEveryone->public_id => true]],
            'member' => [$asMember, [$forPlan->public_id => true, $forEveryone->public_id => true]],
        ];
        foreach ($expected as $who => [$headers, $answers]) {
            foreach ($answers as $id => $inAudience) {
                $this->callOperation('GET', '/api/v1/documents/'.$id, headers: $headers)->assertStatus(200)->assertJsonPath('yours.inAudience', $inAudience);
            }
            $listed = $this->listedInAudience($headers, [$forPlan, $forEveryone]);
            ksort($listed);
            ksort($answers);
            $this->assertSame($answers, $listed, "The list answers {$who} as the read does.");
        }
    }

    /**
     * Whether the list says the caller is in the audience of each of some documents, following its cursor until
     * each is found.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<Document>  $ours  The documents.
     * @return array<string, bool> By the document's id.
     */
    private function listedInAudience(array $headers, array $ours): array
    {
        $wanted = array_flip(array_map(static fn (Document $document): string => $document->public_id, $ours));
        $found = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/documents?limit=100'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $item = (array) $item;
                if (isset($wanted[(string) $item['id']])) {
                    $found[(string) $item['id']] = (bool) ((array) $item['yours'])['inAudience'];
                }
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) && count($found) < count($wanted) ? $next : null;
        } while ($cursor !== null);

        return $found;
    }
}
