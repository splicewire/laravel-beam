<?php

namespace Splicewire\Beam\Particle;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * The only request a tool call constructs (ai-maturity-angle 01 Ruling 4, ticket 09).
 *
 * {@see OperationContext} and the input `rules()` that type-hint it still require a {@see Request}, so an operation
 * invoked with no HTTP request gets this one from {@see OperationInvoker}. It carries exactly two things: the tool's
 * input as the POST body, and the acting member as its user. It has no route, no session, no headers, no cookies and
 * no signature, so a handler or `rules()` that reads anything else off it reads nothing.
 *
 * It is a stopgap with a named end: Ruling 14 defers a request-free `OperationContext`, and that ticket retires this
 * class. Until then, an op is admitted to agents only if its handler and `rules()` read just the user and the input
 * off the request (Ruling 3), which is what this class can answer.
 */
final class DetachedRequest extends Request
{
    /**
     * @param  array<string, mixed>  $input  the tool call's input, as the body an HTTP caller would have posted
     */
    public static function for(array $input, ?Authenticatable $actor): self
    {
        $request = self::create('/', 'POST', $input);
        $request->setUserResolver(fn () => $actor);

        return $request;
    }
}
