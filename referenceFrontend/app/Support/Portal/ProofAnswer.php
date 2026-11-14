<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\GiveFreshProofRequest;
use App\ApiClient\GiveFreshProofRequestWay;
use App\ApiClient\Omitted;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The fresh proof a security form of the portal carries beside its change (docs/design.md POR-16,
 * SEC-59, D200): the proof's id that `beginFreshProof` answered when the page was drawn, the ways it
 * offered, echoed back by the form, and what the person answered. Nothing of it is kept between the two
 * requests: the page asks the proof when it is drawn, and the one post gives it and makes the change.
 *
 * The way is the one whose button was pressed, which is how a passkey's answer comes; otherwise the first
 * of the ways offered whose field was typed in, in the order they were offered. Where the password is a
 * way it is typed in the field of the password in use, and is the answer; beside any other way that field
 * is sent as the password in use, and the server says whether it was asked. Nothing here judges an answer:
 * the server checks the proof and words every refusal.
 */
final readonly class ProofAnswer
{
    /** The form's field that holds the proof's id. */
    public const string PROOF_FIELD = 'freshProofId';

    /** The form's field, sent once for each way offered, that echoes the ways back. */
    public const string WAYS_FIELD = 'ways';

    /** The name of the button that names its way, as a passkey's does. */
    public const string WAY_FIELD = 'way';

    /** The form's field of the password in use, the answer where the password is the way. */
    public const string PASSWORD_IN_USE_FIELD = 'passwordInUse';

    /**
     * The form's field each way that is typed or answered on the page is given in. Each is one of the
     * names App\Support\SecretFields keeps out of the session.
     *
     * @var array<string, string>
     */
    public const array FIELDS = [
        'password' => self::PASSWORD_IN_USE_FIELD,
        'authenticatorCode' => 'code',
        'recoveryCode' => 'recoveryCode',
        'passkeyOrSecurityKey' => 'answer',
    ];

    /**
     * @param  string  $proofId  The proof's id.
     * @param  GiveFreshProofRequestWay  $way  How the person answered.
     * @param  string  $answer  What they answered, as typed, or the browser's answer to the passkey challenge.
     * @param  ?string  $passwordInUse  The password in use beside a way that is not the password; null where none was typed.
     */
    public function __construct(
        public string $proofId,
        public GiveFreshProofRequestWay $way,
        #[\SensitiveParameter] public string $answer,
        #[\SensitiveParameter] public ?string $passwordInUse,
    ) {}

    /**
     * The proof a form answered.
     *
     * @param  Request  $request  The form.
     * @return ?self Null where the form names no proof or answers none of the ways it offered, as after
     *               the proof was given by an emailed link: the change is then sent with no proof given here.
     */
    public static function fromForm(Request $request): ?self
    {
        $proofId = FormInput::filled($request, self::PROOF_FIELD);
        if ($proofId === null) {
            return null;
        }
        $offered = array_values(array_filter(array_map(GiveFreshProofRequestWay::tryFrom(...), FormInput::values($request, self::WAYS_FIELD))));
        $pressed = GiveFreshProofRequestWay::tryFrom(FormInput::text($request, self::WAY_FIELD));
        $way = $pressed !== null && in_array($pressed, $offered, true) ? $pressed : null;
        foreach ($way === null ? $offered : [] as $candidate) {
            if (FormInput::filled($request, self::FIELDS[$candidate->value]) !== null) {
                $way = $candidate;
                break;
            }
        }
        if ($way === null) {
            return null;
        }
        $beside = $way === GiveFreshProofRequestWay::Password ? null : FormInput::filled($request, self::PASSWORD_IN_USE_FIELD);

        return new self($proofId, $way, FormInput::text($request, self::FIELDS[$way->value]), $beside);
    }

    /**
     * The call that gives the proof.
     */
    public function request(): GiveFreshProofRequest
    {
        return new GiveFreshProofRequest($this->way, $this->answer, $this->passwordInUse ?? Omitted::Field);
    }

    /**
     * A refusal of the proof, with each field it names as the page names it: the answer is the field of
     * the way it came by, and the password, named as either, is the field of the password in use.
     *
     * @param  ShownRefusal  $refusal  The refusal as `giveFreshProof` worded it.
     */
    public function onThePage(ShownRefusal $refusal): ShownRefusal
    {
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields[match ($field) {
                'answer', 'way' => self::FIELDS[$this->way->value],
                'password', self::PASSWORD_IN_USE_FIELD => self::PASSWORD_IN_USE_FIELD,
                default => $field,
            }] = $words;
        }

        return new ShownRefusal($refusal->code, $refusal->message, $fields, $refusal->permission);
    }
}
