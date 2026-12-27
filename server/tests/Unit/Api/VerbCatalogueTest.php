<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\Verb;
use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The catalogue of verbs, each with the words a screen shows for it (API-1, API-10).
 */
final class VerbCatalogueTest extends TestCase
{
    public function test_the_catalogue_holds_the_93_verbs_in_order_each_named_for_its_value(): void
    {
        $this->assertSame(['sendEmailConfirmationLink', 'requestReauthentication', 'reset', 'changeSignInAddress', 'identify', 'merge', 'mergeWithSignIn', 'suspend', 'reinstate', 'accept',
            'decline', 'cancel', 'changePricingLevel', 'reactivate', 'end', 'sendSetUpLink', 'setTemporaryPassword', 'preview', 'previewNeeds', 'take', 'release', 'resolve', 'sendTest', 'answer', 'replace', 'enable', 'disable', 'test', 'refuse',
            'replay', 'retry', 'connect', 'finishConnection', 'disconnect', 'repost', 'settleGoneRecord', 'confirm', 'releaseCredit', 'settle', 'pay',
            'recordHandedOverMethods', 'switchBiller', 'complete', 'save', 'quotePrice', 'pause', 'resume', 'subscribe', 'unsubscribe', 'exportPersonalData', 'confirmEmpty', 'previewTake',
            'renew', 'chargeDue', 'close', 'hold', 'sendReminder', 'assign', 'send', 'cancelSend', 'installRelease', 'unlock', 'lock', 'takeOutOfService',
            'returnToService', 'publish', 'repeat', 'message', 'markPosted', 'resetUrl', 'confirmAddress', 'acknowledgeNoShow', 'reissuePass', 'submitAttendance', 'approve',
            'excuseNoShow', 'clearNoShowExcuse', 'lift', 'correct', 'start', 'void', 'rebuild', 'revoke', 'check', 'reopen', 'submit', 'withdraw', 'retire', 'move', 'review', 'addPerson', 'signAgreement', 'sign', 'invoke'], array_map(static fn (Verb $verb): string => $verb->value, Verb::cases()));
        foreach (Verb::cases() as $verb) {
            $this->assertSame(ucfirst($verb->value), $verb->name, 'A case\'s name is its value in UpperCamelCase.');
        }
    }

    public function test_a_verbs_label_is_its_name_split_into_words_the_first_capitalized(): void
    {
        $this->assertSame('Record handed over methods', Verb::RecordHandedOverMethods->label());
        $this->assertSame('Take out of service', Verb::TakeOutOfService->label());
        $this->assertSame('Send test', Verb::SendTest->label());
        $this->assertSame('Publish', Verb::Publish->label());
    }

    public function test_a_verb_whose_split_name_reads_wrong_shows_its_written_label(): void
    {
        $this->assertSame('Send set-up link', Verb::SendSetUpLink->label());
    }

    public function test_the_rule_of_a_verbs_name_fails_a_preposition_a_standard_methods_word_and_a_batch_and_passes_the_three_by_name(): void
    {
        $this->assertSame([
            'payOutForCredit  verbName: the verb payOutForCredit holds the preposition for',
            'getQuote  verbName: the verb getQuote begins with get, a standard method\'s word',
            'deleteByHand  verbName: the verb deleteByHand begins with delete, a standard method\'s word',
            'deleteByHand  verbName: the verb deleteByHand holds the preposition by',
            'Publish  verbName: the verb Publish is not in lowerCamelCase',
            'batchChange  verbName: the verb batchChange begins with batch, and a change of several records is one call for each',
        ], array_map(static fn (Finding $finding): string => $finding->function.'  '.$finding->rule.': '.$finding->detail,
            StandardsChecker::verbFindings(['payOutForCredit', 'getQuote', 'deleteByHand', 'Publish', 'batchChange', 'takeOutOfService', 'returnToService', 'mergeWithSignIn', 'settle', 'listen'])),
            'listen passes: a word that only begins with a standard method\'s letters is not that word.');
        $this->assertSame([], StandardsChecker::verbFindings(array_map(static fn (Verb $verb): string => $verb->value, Verb::cases())), 'Every verb of the catalogue keeps the rule.');
    }
}
