<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\Registrations\SignatureRequestDelivery;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;

/**
 * The single-purpose link of a signature request sent by email (docs/design.md AGR-6, SEC-32): it reads that
 * one request and signs its agreement through it, and nothing else. It goes to the person the request names,
 * the person waiting or a parent or guardian on record, or to the typed address alone, which belongs to
 * nobody on record. It works while the request is open, so it stops once its agreement is signed through it or
 * the request ends. It opens a page of the frontend with the secret in its query, never its path (LOG-3),
 * and opening it changes nothing. A link is made only in the worker that sends the message it is in.
 */
final readonly class SignatureRequestLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = FrontendPaths::SIGNATURE_REQUEST_LINK;

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  SignatureRequests  $requests  The requests, and where each stands.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private SignatureRequests $requests,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of the link of a request, made now; null where no first-party frontend is registered, or the
     * request no longer stands.
     *
     * @param  SignatureRequest  $request  The request.
     */
    public function link(SignatureRequest $request): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::SignatureRequest, $request->public_id);

        return $secret instanceof Refusal ? null : $frontend->to(self::PATH, ['secret' => $secret]);
    }

    /**
     * A request a link is issued for, with whom it goes to: the person it names, or the typed address
     * alone. A code's request has no link.
     *
     * @param  string  $requestId  The request's public id.
     */
    public function subject(string $requestId): ?LinkSubject
    {
        $request = $this->requests->find($requestId);
        if ($request === null || $request->delivery !== SignatureRequestDelivery::Email || $request->sent_to_address === null) {
            return null;
        }
        if ($request->sent_to_person_id === null) {
            return new LinkSubject($request, null, $request->sent_to_address);
        }
        $person = Person::query()->whereKey($request->sent_to_person_id)->first();

        return $person === null ? null : new LinkSubject($request, $person);
    }

    /**
     * Whether the link of a request still works: the request is an email's, and open.
     *
     * @param  string  $requestId  The request's public id.
     */
    public function stands(string $requestId): bool
    {
        $request = $this->requests->find($requestId);

        return $request !== null && $request->delivery === SignatureRequestDelivery::Email && $this->requests->statusesOf([$request])[$request->id] === SignatureRequestStatus::Open;
    }
}
