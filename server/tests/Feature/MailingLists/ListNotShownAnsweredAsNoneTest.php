<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

/**
 * A person's choice of a list that does not concern them (docs/design.md SEC-10, MSG-5): the list is judged
 * against the person before anything is chosen, and is refused exactly as an id that names no list is, in
 * the same status and the same words, so a person learns nothing of lists not shown to them. Who may reach a
 * record is a permission, so this part has its full set.
 */
final class ListNotShownAnsweredAsNoneTest extends MailingListsTestCase
{
    public function test_a_list_not_shown_to_the_person_is_answered_as_an_id_that_names_no_list_and_nothing_is_chosen(): void
    {
        [$member] = $this->knownMember();
        [, $as] = $this->signedIn(person: $member);
        $hidden = $this->lists->subscribed(openToPublic: false);
        $path = "/api/v1/people/{$member->public_id}/listSubscriptions/";
        $before = $this->callOperation('GET', "/api/v1/people/{$member->public_id}/listSubscriptions", headers: $as)->assertStatus(200)->json('lists');

        $none = $this->callOperationFromRead('PUT', $path.$this->unknownId()->value, ['subscribed' => true], $as);
        $notShown = $this->callOperationFromRead('PUT', $path.$hidden->public_id, ['subscribed' => true], $as);

        $this->assertSame($none->getStatusCode(), $notShown->getStatusCode());
        $notShown->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($none->json('error'), $notShown->json('error'), 'A list not shown is refused in the words of an id that names no list.');
        $this->assertSame($before, $this->callOperation('GET', "/api/v1/people/{$member->public_id}/listSubscriptions", headers: $as)->json('lists'), 'Nothing is chosen.');
    }
}
