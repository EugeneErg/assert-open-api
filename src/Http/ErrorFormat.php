<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

/**
 * The body a route answers a request with when the request is unreadable (400) or breaks the rules (422).
 */
enum ErrorFormat
{
    /** Problems\Problem of eugene-erg/assert-http, application/problem+json (RFC 9457). */
    case Problem;

    /** The format of Laravel: {message, errors: {path: [messages]}}, application/json. */
    case Laravel;
}
