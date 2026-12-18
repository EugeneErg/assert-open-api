<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Location;
use EugeneErg\AssertHttp\Attributes\Path;
use EugeneErg\AssertHttp\Fields;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;

/**
 * A route of a framework as the document needs it: what an adapter reads from its router, and nothing of the
 * router itself. The adapter makes one for every path and the bridge turns it into an operation.
 *
 * The path is a template of OpenAPI — `/orders/{id}` — with the requirements of the router taken out of it and
 * kept in $requirements, and with an optional segment already made into two routes. A route of several methods
 * gives an operation for each; a route of no methods (any of them) has no description.
 */
final readonly class RouteDescription
{
    /** The methods of an operation; query is of OpenAPI 3.2, and the document refuses it in an older version. */
    public const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'];

    /** @var non-empty-list<string> */
    public array $methods;

    /**
     * @param list<string>              $methods      in small letters, each once; checked, not trusted
     * @param null|string               $name         the name of the route, for the operationId; the routes made
     *                                                from one route of the router share it
     * @param null|class-string         $request      the class with #[FromRequest] the controller takes
     * @param list<string>              $consumes     the media types the adapter reads a body in
     * @param array<string, string>     $requirements the pattern of PCRE the router matches a variable of the
     *                                                template with, whole, by its name: '{^(?:\d+)$}sDu'. It
     *                                                describes the variable the request class does not
     * @param list<ResponseDescription> $responses    from #[Responds]; 400, 401, 403 and 422 are added by the
     *                                                bridge. Responses of one status with bodies of different
     *                                                classes — a union of replies — are one response whose body
     *                                                is any of them (anyOf); the same response twice is refused
     * @param null|Access               $access       null for a route open to anyone: an adapter that cannot
     *                                                tell the access of a route fails rather than guess
     * @param list<string>              $tags
     * @param null|string               $summary      what the operation does, in a line: the first line of the
     *                                                PHPDoc of the action
     * @param null|string               $description  the rest of it
     */
    public function __construct(
        public string $path,
        array $methods,
        public ?string $name = null,
        public ?string $request = null,
        public array $consumes = ['application/json'],
        public array $requirements = [],
        public array $responses = [],
        public ?Access $access = null,
        public ErrorFormat $errors = ErrorFormat::Problem,
        public array $tags = [],
        public bool $deprecated = false,
        public ?string $summary = null,
        public ?string $description = null,
    ) {
        if (!str_starts_with($path, '/')) {
            throw new InvalidArgumentException(\sprintf('The path "%s" starts with "/".', $path));
        }

        if (preg_match('{\{[^{}/]*[?<]}', $path) === 1) {
            throw new InvalidArgumentException(\sprintf(
                'The path "%s" is a template of the router, not of OpenAPI: take out the requirements and make '
                . 'an optional segment into two routes.',
                $path,
            ));
        }

        $this->methods = self::methods($methods);

        if ($summary === '') {
            throw new InvalidArgumentException(\sprintf('Route "%s" has a summary or none, not an empty one.', $path));
        }

        if ($description === '') {
            throw new InvalidArgumentException(\sprintf(
                'Route "%s" has a description or none, not an empty one.',
                $path,
            ));
        }

        if ($name === '') {
            throw new InvalidArgumentException(\sprintf('Route "%s" has a name or none, not an empty one.', $path));
        }

        preg_match_all('{\{([^{}/]+)\}}', $path, $matches);
        $variables = array_flip($matches[1]);

        if ($request !== null) {
            self::assertRequest($request, $path, $variables, $consumes);
        }

        self::assertResponses($responses, $path);

        foreach (array_keys($requirements) as $variable) {
            if (!isset($variables[$variable])) {
                throw new InvalidArgumentException(\sprintf(
                    'The path "%s" has no variable "%s" to require a pattern of.',
                    $path,
                    $variable,
                ));
            }
        }
    }

    /**
     * The request is a class with #[FromRequest] that the route can give: each field of the path is a variable of
     * the template, and a field of the body has a media type to come in.
     *
     * @param array<array-key, int> $variables
     * @param list<string>          $consumes
     */
    private static function assertRequest(string $request, string $path, array $variables, array $consumes): void
    {
        if (!class_exists($request)) {
            throw new InvalidArgumentException(\sprintf('There is no request class %s.', $request));
        }

        if ((new ReflectionClass($request))->getAttributes(FromRequest::class) === []) {
            throw new InvalidArgumentException(\sprintf('The request class %s has no #[FromRequest].', $request));
        }

        foreach (Fields::of($request) as [$key, $member]) {
            $location = null;

            foreach ($member->getAttributes(Location::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $location = $attribute->newInstance();
            }

            if ($location === null) {
                if ($consumes === []) {
                    throw new InvalidArgumentException(\sprintf(
                        'The route "%s" reads a body into %s::$%s, and consumes no media type to read it from.',
                        $path,
                        $request,
                        $member->getName(),
                    ));
                }
            } elseif ($location instanceof Path && !isset($variables[$location->name ?? $key])) {
                throw new InvalidArgumentException(\sprintf(
                    'The path "%s" has no variable "%s" for %s::$%s.',
                    $path,
                    $location->name ?? $key,
                    $request,
                    $member->getName(),
                ));
            }
        }
    }

    /**
     * @param list<ResponseDescription> $responses
     */
    private static function assertResponses(array $responses, string $path): void
    {
        /** @var array<string, ResponseDescription> $seen */
        $seen = [];

        foreach ($responses as $response) {
            $key = serialize([$response->status, $response->class, $response->mediaType]);

            if (isset($seen[$key])) {
                throw new InvalidArgumentException(\sprintf(
                    'The route "%s" declares the response %d %s twice.',
                    $path,
                    $response->status,
                    $response->class ?? 'without a body',
                ));
            }

            $seen[$key] = $response;
        }
    }

    /**
     * @param list<string> $methods
     *
     * @return non-empty-list<string>
     */
    private static function methods(array $methods): array
    {
        if ($methods === []) {
            throw new InvalidArgumentException(
                'A route names its methods: one that takes any method has no description.',
            );
        }

        $known = array_flip(self::METHODS);

        foreach ($methods as $method) {
            if (!isset($known[$method])) {
                throw new InvalidArgumentException(\sprintf(
                    '"%s" is not a method of an operation; the methods are %s, in small letters.',
                    $method,
                    implode(', ', self::METHODS),
                ));
            }
        }

        if (\count(array_unique($methods)) !== \count($methods)) {
            throw new InvalidArgumentException(\sprintf('The methods %s repeat.', implode(', ', $methods)));
        }

        return $methods;
    }
}
