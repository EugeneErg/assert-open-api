<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\AssertHttp\Attributes\Status;
use EugeneErg\AssertHttp\Problems\FailureException;

/**
 * A second failure of 404: one response of the document with Missing.
 */
#[Status(404)]
final class Vanished extends FailureException {}
