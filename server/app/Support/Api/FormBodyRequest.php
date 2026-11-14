<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Requests\ApiRequest;

/**
 * The form request of an operation whose body is a form, `application/x-www-form-urlencoded`, and not
 * JSON (docs/design.md API-1, SEC-17): for a caller that cannot send JSON, such as a mail application
 * pressing a one-click unsubscribe (decision 47 of the plan). Its rules declare the form's fields as any
 * request's do, and each is text; the contract writes the body as a form of those fields, and the
 * generated client sends it as one.
 *
 * Everything else is as for a JSON body: a field it does not declare is refused, a blank is refused, and
 * the caller is identified as any caller is. A body sent as JSON is refused, as a form is refused by an
 * operation that takes JSON.
 */
abstract class FormBodyRequest extends ApiRequest
{
    /** The type its body is sent as. */
    public const string CONTENT_TYPE = 'application/x-www-form-urlencoded';
}
