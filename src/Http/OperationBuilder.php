<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\EcmaPattern;
use EugeneErg\AssertOpenApi\FieldDoc;
use EugeneErg\AssertHttp\Attributes\Body;
use EugeneErg\AssertHttp\Attributes\Cookie;
use EugeneErg\AssertHttp\Attributes\Header;
use EugeneErg\AssertHttp\Attributes\Location;
use EugeneErg\AssertHttp\Attributes\Path;
use EugeneErg\AssertHttp\Attributes\Query;
use EugeneErg\AssertHttp\Fields;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\OpenApi\Components\Parameters\Cookie\Cookies;
use EugeneErg\OpenApi\Components\Parameters\Cookie\SchemaParameter as CookieParameter;
use EugeneErg\OpenApi\Components\Parameters\Cookie\Style as CookieStyle;
use EugeneErg\OpenApi\Components\Headers as ResponseHeaders;
use EugeneErg\OpenApi\Components\Parameters\Header\Headers;
use EugeneErg\OpenApi\Components\Parameters\Header\SchemaParameter as HeaderParameter;
use EugeneErg\OpenApi\Components\Parameters\Parameters;
use EugeneErg\OpenApi\Components\Parameters\Path\Paths;
use EugeneErg\OpenApi\Components\Parameters\Path\SchemaParameter as PathParameter;
use EugeneErg\OpenApi\Components\Parameters\Path\Style as PathStyle;
use EugeneErg\OpenApi\Components\Parameters\Query\Queries;
use EugeneErg\OpenApi\Components\Parameters\Query\SchemaParameter as QueryParameter;
use EugeneErg\OpenApi\Components\Parameters\Query\Style as QueryStyle;
use EugeneErg\OpenApi\Components\RequestBodies\Content;
use EugeneErg\OpenApi\Components\RequestBodies\Contents;
use EugeneErg\OpenApi\Components\RequestBodies\RequestBody;
use EugeneErg\OpenApi\Components\Responses;
use EugeneErg\OpenApi\Components\Responses\Response;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Properties;
use EugeneErg\OpenApi\Components\Schemas\Object\Property;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schema as UntypedSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Components\SecuritySchemes\AbstractSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\Scheme as ApiKeyScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BasicHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\HttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\MutualTlsSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\Oauth2Security\Scheme as Oauth2Scheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\OpenIdConnectSecurityScheme;
use EugeneErg\OpenApi\Paths\Operation;
use EugeneErg\OpenApi\Securities;
use EugeneErg\OpenApi\Securities\Role;
use EugeneErg\OpenApi\Securities\ScopeName;
use EugeneErg\OpenApi\Securities\SecuritySchemes;
use EugeneErg\OpenApi\Tags;
use EugeneErg\OpenApi\Tags\Tag;
use EugeneErg\OpenApi\Version;
use LogicException;
use ReflectionAttribute;
use ReflectionParameter;
use ReflectionProperty;

/**
 * An operation of a route: the parameters and the body from the fields of its request class, the responses it
 * declares and the ones it may give without declaring them, who may call it.
 *
 * The schemas come from the registry, so a class is one schema wherever it is used. A request class is a schema
 * of its own only when all its fields are the body: then the body refers to it. Otherwise the body is the schema
 * of its fields of the body alone, and the fields of the path, the query, the headers and the cookies are
 * parameters — a request class is not written as a schema with `id` and `page` in it.
 */
final readonly class OperationBuilder
{
    /** The headers the specification says a parameter does not describe: the content and the security do. */
    private const array DESCRIBED_ELSEWHERE = ['accept' => 'accept', 'content-type' => 'content-type', 'authorization' => 'authorization'];

    /** Short words for the statuses routes declare most; another status is described by its number. */
    private const array REASONS = [
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        204 => 'No Content',
        301 => 'Moved Permanently',
        302 => 'Found',
        304 => 'Not Modified',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        410 => 'Gone',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
    ];

    /**
     * @param array<string, AbstractSecurityScheme> $schemes the security schemes by their names in components
     */
    public function __construct(
        private SchemaRegistry $registry,
        private ErrorResponses $errors,
        private array $schemes,
        private Version $version,
        private Remarks $remarks,
    ) {}

    public function build(RouteDescription $route, ?string $id): Operation
    {
        [$parameters, $body] = $this->request($route);

        return new Operation(
            responses: $this->responses($route, $body !== null),
            id: $id,
            deprecated: $route->deprecated,
            parameters: $parameters,
            requestBody: $body,
            tags: $route->tags === [] ? null : new Tags(...array_map(static fn(string $name): Tag => new Tag($name), $route->tags)),
            security: $this->security($route->access),
            summary: $route->summary,
            description: $route->description,
        );
    }

    /**
     * Whether every field of a request class is a field of the body, so the class itself is the body.
     *
     * @param class-string $class
     */
    public static function isWholeBody(string $class): bool
    {
        foreach (Fields::of($class) as [, $member]) {
            if (self::location($member) !== null || $member->getAttributes(Body::class) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{?Parameters, ?RequestBody}
     */
    private function request(RouteDescription $route): array
    {
        $paths = [];
        $queries = [];
        $headers = [];
        $cookies = [];
        $requestBody = null;
        $class = $route->request;

        if ($class !== null) {
            $schema = $this->registry->schemaOf($class);
            $properties = $schema instanceof ObjectSchema ? $schema->properties->items : [];
            $body = [];
            $whole = null;
            $description = null;

            foreach (Fields::of($class) as [$key, $member]) {
                // a field the schema does not describe is any value
                $property = $properties[$key] ?? new Property(new UntypedSchema());
                $location = self::location($member);

                $name = $location === null ? $key : $location->name ?? $key;

                if ($location instanceof Path) {
                    $paths[$name] = new PathParameter(
                        schema: $this->required($property->schema, $route, $name),
                        explode: $location->explode,
                        description: FieldDoc::of($class, $member),
                        style: PathStyle::from($location->style->value),
                    );
                } elseif ($location instanceof Query) {
                    $queries[$name] = new QueryParameter(
                        schema: $property->schema,
                        explode: $location->explode,
                        description: FieldDoc::of($class, $member),
                        required: $property->required,
                        style: QueryStyle::from($location->style->value),
                    );
                } elseif ($location instanceof Header && isset(self::DESCRIBED_ELSEWHERE[strtolower((string) $name)])) {
                    // the specification describes these by the content and the security of the operation
                    continue;
                } elseif ($location instanceof Header) {
                    $headers[$name] = new HeaderParameter(
                        schema: $property->schema,
                        explode: $location->explode,
                        description: FieldDoc::of($class, $member),
                        required: $property->required,
                    );
                } elseif ($location instanceof Cookie) {
                    $cookies[$name] = new CookieParameter(
                        schema: $property->schema,
                        explode: $location->explode,
                        description: FieldDoc::of($class, $member),
                        required: $property->required,
                        style: CookieStyle::from($location->style->value),
                    );
                } elseif ($member->getAttributes(Body::class) !== []) {
                    $whole = $property;
                    $description = FieldDoc::of($class, $member);
                } else {
                    $body[$key] = $property;
                }
            }

            $requestBody = $this->body($schema, \count($body) === \count(Fields::of($class)), $whole, $body, $route->consumes, $description);
        }

        // a variable of the path the request class does not describe is a string, of the pattern it requires
        preg_match_all('{\{([^{}/]+)\}}', $route->path, $matches);

        foreach ($matches[1] as $variable) {
            $paths[$variable] ??= new PathParameter(schema: new StringSchema(
                pattern: isset($route->requirements[$variable]) ? $this->requirement($variable, $route->requirements[$variable]) : null,
            ));
        }

        return [
            [...$paths, ...$queries, ...$headers, ...$cookies] === [] ? null : new Parameters(
                headers: Headers::fromArray($headers),
                cookies: Cookies::fromArray($cookies),
                paths: Paths::fromArray($paths),
                queries: Queries::fromArray($queries),
            ),
            $requestBody,
        ];
    }

    /**
     * @param bool                       $all         whether the fields are all the fields of the class
     * @param array<array-key, Property> $fields
     * @param list<string>               $consumes
     * @param null|string                $description of the field that is the whole body
     */
    private function body(AbstractSchema $schema, bool $all, ?Property $whole, array $fields, array $consumes, ?string $description): ?RequestBody
    {
        if ($whole !== null) {
            $bodySchema = $whole->schema;
            $required = $whole->required;
        } elseif ($fields === []) {
            return null;
        } else {
            // the class itself when all of it is the body, so the body refers to its component
            $bodySchema = $all
                ? $schema
                : new ObjectSchema(
                    additionalProperties: !$schema instanceof ObjectSchema || $schema->additionalProperties !== false,
                    properties: Properties::fromArray($fields),
                );
            $required = array_filter($fields, static fn(Property $field): bool => $field->required) !== [];
        }

        $contents = [];

        foreach ($consumes as $mediaType) {
            $contents[$mediaType] = new Content(schema: $bodySchema);
        }

        return new RequestBody(content: new Contents(...$contents), description: $description, required: $required);
    }

    private static function location(ReflectionParameter|ReflectionProperty $member): ?Location
    {
        foreach ($member->getAttributes(Location::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            return $attribute->newInstance();
        }

        return null;
    }

    private function responses(RouteDescription $route, bool $hasBody): Responses
    {
        /** @var array<int, array<string, list<class-string>>> $declared */
        $declared = [];

        foreach ($route->responses as $response) {
            if ($response->hasBody()) {
                $declared[$response->status][$response->mediaType][] = $response->class;
            } else {
                $declared[$response->status] ??= [];
            }
        }

        $responses = [];

        foreach ($declared as $status => $types) {
            $contents = [];
            $answers = [];

            foreach ($types as $mediaType => $classes) {
                $schemas = array_values(array_filter(array_map($this->answered(...), $classes)));
                $answers += array_combine($classes, $classes);

                if ($schemas !== []) {
                    $contents[$mediaType] = new Content(schema: \count($schemas) === 1
                        ? $schemas[0]
                        : new UntypedSchema(anyOf: new Schemas(...$schemas)));
                }
            }

            $responses[$status] = new Response(
                description: self::REASONS[$status] ?? 'Status ' . $status,
                headers: $this->answeredHeaders($answers),
                content: $contents === [] ? null : new Contents(...$contents),
            );
        }

        // what the route may give without declaring it, unless it declares the status itself
        $responses += array_filter([
            400 => $hasBody ? $this->errors->badRequest($route->errors) : null,
            401 => $route->access !== null ? $this->errors->unauthorized : null,
            403 => $route->access?->canForbid() === true ? $this->errors->forbidden : null,
            422 => $route->request !== null ? $this->errors->validationFailed($route->errors) : null,
        ]);
        ksort($responses);

        $named = [];

        foreach ($responses as $status => $response) {
            $named['x' . $status] = $response;
        }

        return new Responses(null, ...($named === [] ? ['default' => new Response(
            description: 'The responses of the route are not declared.',
        )] : $named));
    }

    /**
     * The body of a response of the class: the class itself when all its fields are the body, the field of #[Body],
     * or the fields that are no header and no cookie; null when there are none.
     *
     * @param class-string $class
     */
    private function answered(string $class): ?AbstractSchema
    {
        $schema = $this->registry->schemaOf($class);

        if (self::isWholeBody($class)) {
            return $schema;
        }

        $properties = $schema instanceof ObjectSchema ? $schema->properties->items : [];
        $body = [];

        foreach (Fields::of($class) as [$key, $member]) {
            $property = $properties[$key] ?? new Property(new UntypedSchema());

            if ($member->getAttributes(Body::class) !== []) {
                return $property->schema;
            }

            if (self::location($member) === null) {
                $body[$key] = $property;
            }
        }

        return $body === [] ? null : new ObjectSchema(properties: Properties::fromArray($body));
    }

    /**
     * The headers the classes of a response write: a header of a field is there unless the field is null, or unless
     * the response is of another class; the cookies are in Set-Cookie.
     *
     * @param array<class-string, class-string> $classes
     */
    private function answeredHeaders(array $classes): ?ResponseHeaders
    {
        $schemas = $explode = $descriptions = $written = $cookies = [];

        foreach ($classes as $class) {
            $schema = $this->registry->schemaOf($class);
            $properties = $schema instanceof ObjectSchema ? $schema->properties->items : [];

            foreach (Fields::of($class) as [$key, $member]) {
                $location = self::location($member);
                $name = $location->name ?? $key;

                if ($location instanceof Cookie) {
                    $cookies[$name] = $name;
                }

                // the specification describes the Content-Type of a response by its content
                if (!$location instanceof Header || strtolower((string) $name) === 'content-type') {
                    continue;
                }

                $header = $properties[$key]->schema ?? new UntypedSchema();

                // equal schemas of two classes are one
                if (array_filter($schemas[$name] ?? [], static fn(AbstractSchema $other): bool => ($other <=> $header) === 0) === []) {
                    $schemas[$name][] = $header;
                }

                $descriptions[$name] ??= FieldDoc::of($class, $member);
                $explode[$name] = $location->explode;

                if ($member->getType()?->allowsNull() === false) {
                    $written[$name][] = $class;
                }
            }
        }

        $headers = [];

        foreach ($schemas as $name => $alternatives) {
            $headers[$name] = new HeaderParameter(
                schema: \count($alternatives) === 1 ? $alternatives[0] : new UntypedSchema(anyOf: new Schemas(...$alternatives)),
                explode: $explode[$name] ?? null,
                description: $descriptions[$name] ?? null,
                required: \count($written[$name] ?? []) === \count($classes),
            );
        }

        if ($cookies !== []) {
            $headers['Set-Cookie'] = new HeaderParameter(
                schema: new StringSchema(),
                description: 'Sets the cookies: ' . implode(', ', $cookies) . '.',
            );
        }

        return $headers === [] ? null : ResponseHeaders::fromArray($headers);
    }

    /**
     * The access of the route; a route open to anyone says so — `security: []` — when the document has schemes,
     * or it would not differ from one whose security is not told.
     */
    private function security(?Access $access): ?Securities
    {
        if ($access === null) {
            return $this->schemes === [] ? null : new Securities();
        }

        $alternatives = [];

        foreach ($access->requirements as $requirement) {
            $scheme = $this->schemes[$requirement->scheme] ?? throw new LogicException(\sprintf(
                'There is no security scheme "%s"; the schemes are %s.',
                $requirement->scheme,
                $this->schemes === [] ? 'none' : implode(', ', array_keys($this->schemes)),
            ));
            $items = [$scheme];

            foreach ($requirement->roles as $role) {
                $items[] = $this->role($scheme, $role);
            }

            $alternatives[] = $items;
        }

        return new Securities(...array_map(
            static fn(array $items): SecuritySchemes => new SecuritySchemes(...array_filter($items)),
            $alternatives,
        ));
    }

    /**
     * A role is a scope of OAuth 2 and OpenID Connect in every version, and a role of another scheme from 3.1 on;
     * before 3.1 the 403 alone says it.
     */
    private function role(AbstractSecurityScheme $scheme, string $role): Role|ScopeName|null
    {
        return match (true) {
            $scheme instanceof Oauth2Scheme, $scheme instanceof OpenIdConnectSecurityScheme => new ScopeName($scheme, $role),
            !$this->version->isV31() => null,
            $scheme instanceof ApiKeyScheme,
            $scheme instanceof HttpSecurityScheme,
            $scheme instanceof BasicHttpSecurityScheme,
            $scheme instanceof BearerHttpSecurityScheme,
            $scheme instanceof MutualTlsSecurityScheme => new Role($scheme, $role),
            default => throw new LogicException(\sprintf('%s is no security scheme of OpenAPI.', $scheme::class)),
        };
    }

    /**
     * The schema of a variable the request class describes, and the pattern the route requires of it beside: the
     * router answers 404 to anything else before the class sees it. The pattern goes into a part without a type, so
     * it holds for a variable of any type: a pattern says nothing of an integer, the class says that.
     */
    private function required(AbstractSchema $schema, RouteDescription $route, int|string $variable): AbstractSchema
    {
        $pattern = isset($route->requirements[$variable]) ? $this->requirement($variable, $route->requirements[$variable]) : null;

        return $pattern === null
            ? $schema
            : new UntypedSchema(allOf: new Schemas($schema, new StringSchema(pattern: $pattern, declareType: false)));
    }

    /**
     * The pattern a route requires of a variable, a whole one of PCRE as the router matches it, written as one of
     * ECMA-262; none, and the variable left a string of any value, when ECMA-262 cannot say it.
     */
    private function requirement(int|string $variable, string $pattern): ?string
    {
        $ecma = EcmaPattern::of($pattern);

        if (\is_string($ecma)) {
            $this->remarks->unexpressed[] = new Unexpressed('path.' . $variable, 'requirement', $ecma);

            return null;
        }

        foreach ($ecma->notes as $message) {
            $this->remarks->notes[] = new Note('path.' . $variable, 'requirement', $message);
        }

        return $ecma->pattern;
    }
}
