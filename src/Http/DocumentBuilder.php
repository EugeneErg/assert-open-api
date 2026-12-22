<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use Closure;
use EugeneErg\AssertHttp\Problems\Problem;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\OpenApi\Components;
use EugeneErg\OpenApi\Components\Responses;
use EugeneErg\OpenApi\Components\Responses\Response;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Components\SecuritySchemes;
use EugeneErg\OpenApi\Components\SecuritySchemes\AbstractSecurityScheme;
use EugeneErg\OpenApi\Info;
use EugeneErg\OpenApi\Openapi;
use EugeneErg\OpenApi\Paths;
use EugeneErg\OpenApi\Paths\Path;
use EugeneErg\OpenApi\Servers;
use EugeneErg\OpenApi\Tags;
use EugeneErg\OpenApi\Tags\Tag;
use EugeneErg\OpenApi\Version;
use LogicException;

/**
 * The document of the routes an adapter describes: the operations, and the schemas, the responses and the security
 * schemes they share in components.
 *
 *     $document = (new DocumentBuilder(new Info('Shop', '1'), ['bearer' => new BearerHttpSecurityScheme()]))
 *         ->build($routes);
 *     (new Builder(...['openapi.json' => $document->openapi]))->save($directory);
 *
 * The operationId is the name of the route; when one name makes several operations — several methods, an
 * optional segment made into two paths — the method is added, and a number after it if that is still not enough.
 */
final readonly class DocumentBuilder
{
    /**
     * @param array<string, AbstractSecurityScheme> $securitySchemes by the names the routes require them by
     * @param null|Closure(class-string): string    $namer           the name of the schema of a class without
     *                                                               #[SchemaName]
     * @param null|Servers                          $servers         where the API is served
     */
    public function __construct(
        private Info $info,
        private array $securitySchemes = [],
        private Version $version = Version::V310,
        private ?Closure $namer = null,
        private ?Servers $servers = null,
        /** an example of each pattern of a string: the simplest string it matches. Off: an example is a promise */
        private bool $examples = false,
    ) {}

    /**
     * @param list<RouteDescription> $routes
     */
    public function build(array $routes): Document
    {
        $requests = [];
        $answers = [];
        $classes = [Problem::class];
        $tags = [];

        foreach ($routes as $route) {
            if ($route->request !== null) {
                $requests[$route->request] = $route->request;
                $classes[] = $route->request;
            }

            foreach ($route->responses as $response) {
                if ($response->class !== null) {
                    $classes[] = $response->class;
                    $answers[$response->class] = $response->class;
                }
            }

            foreach ($route->tags as $tag) {
                $tags[$tag] = $tag;
            }
        }

        $registry = new SchemaRegistry($classes, $this->namer, $this->version, $this->examples);
        $errors = new ErrorResponses($registry);
        $remarks = new Remarks();
        $operations = new OperationBuilder($registry, $errors, $this->securitySchemes, $this->version, $remarks);
        $ids = self::ids($routes);
        $paths = [];
        $responses = [];

        foreach ($routes as $index => $route) {
            foreach ($route->methods as $method) {
                if (isset($paths[$route->path][$method])) {
                    throw new LogicException(\sprintf('Two routes are %s %s.', strtoupper($method), $route->path));
                }

                $operation = $operations->build($route, $ids[$index][$method] ?? null);
                $paths[$route->path][$method] = $operation;

                foreach ($operation->responses->items ?? [] as $response) {
                    $responses[spl_object_id($response)] = $response;
                }
            }
        }

        $schemas = self::schemas($registry, $requests, $answers, $errors, $responses);
        $classes = [];

        foreach ($registry->schemas as $class => $schema) {
            $name = array_search($schema, $schemas, true);

            if (\is_string($name)) {
                $classes[$name] = $class;
            }
        }

        return new Document(
            new Openapi(
                info: $this->info,
                servers: $this->servers,
                components: new Components(
                    schemas: Schemas::fromArray($schemas),
                    responses: new Responses(null, ...self::shared($errors, $responses)),
                    securitySchemes: new SecuritySchemes(...$this->securitySchemes),
                ),
                paths: new Paths(null, ...array_map(
                    static fn(array $methods): Path => new Path(...$methods),
                    $paths,
                )),
                tags: new Tags(...array_map(static fn(string $name): Tag => new Tag($name), array_values($tags))),
                version: $this->version,
            ),
            [...$registry->unexpressed, ...$remarks->unexpressed],
            $classes,
            [...$registry->notes, ...$remarks->notes],
        );
    }

    /**
     * The operationId of each method of each route: its name while it is the only one, then with the method, then
     * with a number.
     *
     * @param list<RouteDescription> $routes
     *
     * @return array<int, array<string, string>>
     */
    private static function ids(array $routes): array
    {
        /** @var array<string, list<array{int, string}>> $byName */
        $byName = [];

        foreach ($routes as $index => $route) {
            foreach ($route->methods as $method) {
                if ($route->name !== null) {
                    $byName[$route->name][] = [$index, $method];
                }
            }
        }

        /** @var array<string, list<array{int, string}>> $byCandidate */
        $byCandidate = [];

        foreach ($byName as $name => $operations) {
            foreach ($operations as [$index, $method]) {
                $byCandidate[\count($operations) === 1 ? $name : $name . '.' . $method][] = [$index, $method];
            }
        }

        $ids = [];

        foreach ($byCandidate as $candidate => $operations) {
            foreach ($operations as $number => [$index, $method]) {
                $ids[$index][$method] = \count($operations) === 1 ? (string) $candidate : $candidate . '.' . ($number + 1);
            }
        }

        return $ids;
    }

    /**
     * The schemas of components: every class but one of a request or a response whose fields are not all the body —
     * its body is a schema of those fields, and it is no schema of its own. A class of a response another class holds
     * is one still: there all its fields are written.
     *
     * @param array<class-string, class-string> $requests
     * @param array<class-string, class-string> $answers
     * @param array<int, object>                $responses the responses the operations give, by object id
     *
     * @return array<string, AbstractSchema>
     */
    private static function schemas(SchemaRegistry $registry, array $requests, array $answers, ErrorResponses $errors, array $responses): array
    {
        $hidden = [];

        foreach ($requests as $class) {
            if (!OperationBuilder::isWholeBody($class) && isset($registry->held[$class])) {
                throw new LogicException(\sprintf(
                    'The request class %s is also a field of another class, where it would be a schema with the '
                    . 'fields of the path and the query in it: give that field a class of its own.',
                    $class,
                ));
            }

        }

        foreach ($requests + $answers as $class) {
            if (!OperationBuilder::isWholeBody($class) && !isset($registry->held[$class])) {
                $hidden[spl_object_id($registry->schemaOf($class))] = $class;
            }
        }

        $schemas = array_filter(
            $registry->components,
            static fn(object $schema): bool => !isset($hidden[spl_object_id($schema)]),
        );

        if (isset($responses[spl_object_id($errors->laravelValidationFailed)])) {
            $schemas['LaravelValidationErrors'] = $errors->laravelErrors;
        }

        return $schemas;
    }

    /**
     * The shared responses the operations give.
     *
     * @param array<int, object> $responses
     *
     * @return array<string, Response>
     */
    private static function shared(ErrorResponses $errors, array $responses): array
    {
        return array_filter(
            [
                'BadRequest' => $errors->badRequest,
                'Unauthorized' => $errors->unauthorized,
                'Forbidden' => $errors->forbidden,
                'ValidationFailed' => $errors->validationFailed,
                'LaravelValidationFailed' => $errors->laravelValidationFailed,
                'LaravelBadRequest' => $errors->laravelBadRequest,
            ],
            static fn(Response $response): bool => isset($responses[spl_object_id($response)]),
        );
    }
}
