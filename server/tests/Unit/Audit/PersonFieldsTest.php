<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\People\Person as PersonAnswer;
use App\Models\People\Person;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonFields;
use Illuminate\Support\Str;
use Tests\Support\Audit\AuditedLink;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * Which kept-apart values in the trail are a person's fields (docs/design.md AUD-7, AUD-9, SEC-10): each
 * is declared on its model beside its audit class, names the answer fields its visibility class is read
 * from, and every model that declares any is registered; a sensitive column of a record that refers to
 * a person is declared or named here as read by nobody, so none is left shown to nobody by mistake.
 */
final class PersonFieldsTest extends TestCase
{
    /** The sensitive columns of records that refer to a person and that no answer carries, which nobody reads in the trail, each with why. */
    private const array READ_BY_NOBODY = [
        'App\Models\Notifications\Message' => ['parameters' => 'the values a notification was filled with, which no answer gives'],
        'App\Models\People\SignInAddressChange' => ['previous_address' => 'the sign-in part\'s record of a change, whose addresses the contact point\'s own history carries', 'address' => 'as the previous address'],
        'App\Models\People\SignInAddressCheck' => ['new_address' => 'an address an admin checked against an ID before it was given, kept as the check\'s evidence'],
        'App\Models\SignInPages\SignInLink' => ['new_address' => 'the address a link was sent to confirm, which the contact point carries once confirmed'],
        'App\Models\SignIn\SinglePurposeLink' => ['address' => 'the address a link went to where it is no person\'s on record, which no answer gives'],
        'App\Models\SignIn\SignInSession' => ['address' => 'the address a link\'s session stands for where it names no person, which no answer gives', 'made_from_address' => 'the network address a session was made from, which no answer gives'],
        'App\Models\Badges\BadgeEnrollment' => ['name' => 'what a phone enrolled for a badge is listed by, which its answer gives with no visibility class'],
        'App\Models\Tasks\TaskNote' => ['text' => 'a note by the person who wrote it, about a task, not a field of a person'],
        'App\Models\Checkouts\Checkout' => ['attempt_address' => 'the network address a checkout was started from, which the checkout guard counts it by and no answer gives'],
        'App\Models\Registrations\EventWaitlistEntry' => ['address' => 'the address of a place on a waitlist made without signing in, which is no person\'s on record and which only an admin who lists who is registered is given'],
        'App\Models\Memberships\GraceExtension' => ['reason' => 'an admin\'s words about a member\'s circumstances on a row that names the membership and the admin, never the member, which the membership\'s answer gives to admins'],
        'App\Models\Memberships\MembershipInvitation' => ['legal_name' => 'the legal name a payer typed to invite someone, which no person\'s record holds until they accept', 'email' => 'the address a payer typed to invite someone, which is no person\'s on record until they accept'],
        'App\Models\Imports\ImportLink' => ['tied_chat_account' => 'the transport\'s id of the chat account an import last tied, kept so an untie by hand is not undone, which no answer gives'],
        'App\Models\LegacySubscriptions\LegacySubscription' => ['payer_email' => 'the payer\'s address at the payment company, which a notice is matched by, and which no answer gives yet'],
        'App\Models\Registrations\SignatureRequest' => ['sent_to_address' => 'the address a link to sign the agreement went to, which may be typed and so no person\'s on record, and which no answer gives whole'],
        'App\Models\NoShows\NoShowAppeal' => [
            'reason' => 'a person\'s words when they appealed a no-show, which only the appeal\'s own read gives, to an admin who reads blocks, the appeal naming no person but through its registration',
            'decline_reason' => 'an admin\'s words when an appeal was declined, which only the appeal\'s own read gives, to an admin who reads blocks',
        ],
        'App\Models\Registrations\Registration' => [
            'no_show_excuse_reason' => 'an admin\'s words when a no-show was excused, which only a caller who sees who is registered for every event is given, on the registration',
            'completion_note' => 'an instructor\'s words when a person did not complete a class, which only a reader of the class\'s roster and a caller who sees who is registered are given, never the person',
        ],
        'App\Models\Access\AccessRecord' => [
            'person_id' => 'who came in at a check, which only the access record\'s own read gives, under its permission, a recent reauthentication and the steward\'s limit',
            'tool_id' => 'where a check was, read as the person is',
            'area_id' => 'where a check was, read as the person is',
            'class_pass_id' => 'the class pass shown, which names its registration and so the person, read as the person is',
        ],
        'App\Models\Violations\Violation' => [
            'happened' => 'the admins\' words of what happened, which only a caller who reads violations for this one is given, never the person',
            'words_for_person' => 'the words for the person, given with the violation under its permission and to the person only where its type tells them',
            'consequence' => 'what follows, which only a caller who reads violations for this one is given',
            'links' => 'the evidence\'s addresses, which only a caller who reads violations for this one is given',
            'withdraw_reason' => 'an admin\'s words when a violation was withdrawn, which only a caller who reads violations for this one is given',
            'review' => 'the board\'s words, which only a caller who reads violations for this one is given',
        ],
        'App\Models\Access\ToolSession' => [
            'person_id' => 'who used a tool, which only the tool sessions\' own list gives, under the access record\'s permission, a recent reauthentication and the steward\'s limit',
            'tool_id' => 'which tool a session was at, read as the person is',
        ],
    ];

    public function test_every_sensitive_column_of_a_record_that_refers_to_a_person_is_declared_or_named_as_read_by_nobody(): void
    {
        $findings = [];
        foreach (AuditedModelCensus::applicationModels() as $model) {
            $refersToPerson = false;
            foreach ($model::auditReferences() as $reference) {
                $refersToPerson = $refersToPerson || $reference->record === Person::class;
            }
            if (! $refersToPerson && $model !== Person::class) {
                continue;
            }
            $declared = $model::auditPersonFields()->fields ?? [];
            foreach ($model::auditClasses() as $column => $class) {
                if ($class === AuditClass::Sensitive && ! isset($declared[$column]) && ! isset(self::READ_BY_NOBODY[$model][$column])) {
                    $findings[] = "{$model}: {$column}";
                }
            }
        }

        $this->assertSame([], $findings, 'A sensitive column of a person\'s record is read in the trail by whoever may see it, so it is declared in auditPersonFields(), or named in READ_BY_NOBODY with why.');
    }

    public function test_a_contact_point_is_read_under_the_sign_in_class_only_where_it_was_the_sign_in_address(): void
    {
        $point = $this->app->make(PersonFieldRecords::class)->forType('contactPoint');
        $this->assertNotNull($point);

        $this->assertSame([VisibilityClass::Profile], $point->classesOf('value', ['forSignIn' => false]));
        $this->assertSame([VisibilityClass::Profile], $point->classesOf('value'));
        $this->assertSame([VisibilityClass::Profile, VisibilityClass::Private], $point->classesOf('value', ['forSignIn' => true]));
        $this->assertSame(['forSignIn'], $point->stateFields());
    }

    public function test_the_sensitive_fields_of_memberships_messages_and_chat_accounts_are_their_persons(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $membership = $records->forType('membership');
        $message = $records->forType('message');
        $account = $records->forType('chatAccount');
        $this->assertNotNull($membership);
        $this->assertNotNull($message);
        $this->assertNotNull($account);

        $this->assertSame([VisibilityClass::Admin], $membership->classesOf('assignmentReason'));
        $this->assertSame([VisibilityClass::Admin], $membership->classesOf('endReason'));
        $this->assertSame('personId', $membership->personField());
        $this->assertSame([VisibilityClass::Messages, VisibilityClass::Profile], $message->classesOf('address'));
        $this->assertSame([], $message->classesOf('parameters'));
        $this->assertSame([VisibilityClass::Profile], $account->classesOf('account'));
    }

    public function test_a_suspensions_reason_a_sessions_device_and_name_a_saved_methods_hints_and_a_second_factors_name_are_their_persons(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $suspension = $records->forType('suspension');
        $session = $records->forType('signInSession');
        $method = $records->forType('paymentMethod');
        $passkey = $records->forType('passkey');
        $authenticator = $records->forType('authenticator');
        $this->assertNotNull($suspension);
        $this->assertNotNull($session);
        $this->assertNotNull($method);
        $this->assertNotNull($passkey);
        $this->assertNotNull($authenticator);

        $this->assertSame([VisibilityClass::Admin], $suspension->classesOf('reason'));
        $this->assertSame([VisibilityClass::Private], $session->classesOf('name'));
        $this->assertSame([VisibilityClass::Private], $session->classesOf('device'));
        $this->assertSame([], $session->classesOf('madeFromAddress'));
        foreach (['brand', 'lastFour', 'expiryMonth', 'expiryYear'] as $hint) {
            $this->assertSame([VisibilityClass::Money], $method->classesOf($hint), $hint);
        }
        $this->assertSame([VisibilityClass::Private], $passkey->classesOf('name'));
        $this->assertSame([VisibilityClass::Private], $authenticator->classesOf('name'));
        foreach ([$suspension, $session, $method, $passkey, $authenticator] as $declared) {
            $this->assertSame('personId', $declared->personField());
        }
        $this->assertNull($records->forType('badgeEnrollment'));
        $this->assertNull($records->forType('importedPaymentDetail'));
    }

    public function test_every_declared_person_field_is_a_sensitive_column_whose_class_the_answer_declares_and_its_person_a_reference(): void
    {
        $findings = [];
        foreach (AuditedModelCensus::applicationModels() as $model) {
            $declared = $model::auditPersonFields();
            if ($declared === null) {
                continue;
            }
            $classes = $model::auditClasses();
            foreach ($declared->fields as $column => $answered) {
                if (($classes[$column] ?? null) !== AuditClass::Sensitive) {
                    $findings[] = "{$model}: {$column} is not a sensitive column";
                }
                if ($answered === [] || $declared->classesOf(Str::camel($column)) === []) {
                    $findings[] = "{$model}: {$column} names no answer field";
                }
            }
            if ($declared->personColumn !== null && ! isset($model::auditReferences()[$declared->personColumn])) {
                $findings[] = "{$model}: {$declared->personColumn} is not a reference";
            }
        }

        $this->assertSame([], $findings);
    }

    public function test_every_model_that_declares_person_fields_is_registered(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $unregistered = [];
        foreach (AuditedModelCensus::applicationModels() as $model) {
            if ($model::auditPersonFields() !== null && $records->forType((new $model)->auditRecordType()) === null) {
                $unregistered[] = $model;
            }
        }

        $this->assertSame([], $unregistered);
        $this->assertNotNull($records->forType('person'));
        $this->assertNotNull($records->forType('contactPoint'));
    }

    public function test_a_persons_fields_are_read_by_the_classes_their_answer_fields_declare(): void
    {
        $records = $this->app->make(PersonFieldRecords::class);
        $person = $records->forType('person');
        $point = $records->forType('contactPoint');
        $this->assertNotNull($person);
        $this->assertNotNull($point);

        $this->assertSame([VisibilityClass::Private], $person->classesOf('dateOfBirth'));
        $this->assertSame([VisibilityClass::Private], $person->classesOf('statedAge'), 'The age stated is read as the date of birth is.');
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('displayName'), 'An earlier display name is read in the audit trail as the legal name is.');
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('legalName'));
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('postalLine1'));
        $this->assertSame([VisibilityClass::Profile], $person->classesOf('emergencyContactPhone'));
        $this->assertSame([], $person->classesOf('mergedIntoPersonId'));
        $this->assertNull($person->personField());
        $this->assertSame([VisibilityClass::Profile, VisibilityClass::Private], $point->classesOf('value', ['forSignIn' => true]));
        $this->assertSame('personId', $point->personField());
    }

    public function test_an_answer_field_with_no_visibility_class_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        (new PersonFields(['name' => [new PersonField(PersonAnswer::class, 'nothingHere')]]))->classesOf('name');
    }

    public function test_a_model_that_declares_no_person_fields_cannot_be_registered(): void
    {
        $this->expectException(\LogicException::class);
        (new PersonFieldRecords)->add(AuditedLink::class);
    }

    public function test_a_type_is_registered_once(): void
    {
        $records = new PersonFieldRecords;
        $records->add(Person::class);

        $this->expectException(\LogicException::class);
        $records->add(Person::class);
    }
}
