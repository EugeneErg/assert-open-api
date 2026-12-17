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
     */
    public function __construct(
        private Info $info,
        private array $securitySchemes = [],
        private Version $version = Version::V310,
        private ?Closure $namer = null,
    ) {}

    /**
     * @param list<RouteDescription> $routes
     */
    public function build(array $routes): Document
    {
        $requests = [];
        $bodies = [];
        $classes = [Problem::class];
        $tags = [];

        foreach ($routes as $route) {
            if ($route->request !== null) {
                $requests[$route->request] = true;
                $classes[] = $route->request;
            }

            foreach ($route->responses as $response) {
                if ($response->class !== null) {
                    $classes[] = $response->class;
                    $bodies[$response->class] = true;
                }
            }

            foreach ($route->tags as $tag) {
                $tags[$tag] ??= new Tag($tag);
            }
        }

        $registry = new SchemaRegistry(array_values(array_unique($classes)), $this->namer);
        $errors = new ErrorResponses($registry);
        $operations = new OperationBuilder($registry, $errors, $this->securitySchemes, $this->version);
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

        return new Document(
            new Openapi(
                info: $this->info,
                components: new Components(
                    schemas: new Schemas(...self::schemas($registry, array_diff_key($requests, $bodies), $errors, $responses)),
                    responses: new Responses(null, ...self::shared($errors, $responses)),
                    securitySchemes: new SecuritySchemes(...$this->securitySchemes),
                ),
                paths: new Paths(null, ...array_map(
                    static fn(array $methods): Path => new Path(...$methods),
                    $paths,
                )),
                tags: new Tags(...array_values($tags)),
                version: $this->version,
            ),
            $registry->unexpressed,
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
        $count = [];

        foreach ($routes as $route) {
            if ($route->name !== null) {
                $count[$route->name] = ($count[$route->name] ?? 0) + \count($route->methods);
            }
        }

        $candidates = [];

        foreach ($routes as $index => $route) {
            foreach ($route->methods as $method) {
                if ($route->name !== null) {
                    $candidates[$index][$method] = ($count[$route->name] ?? 0) === 1 ? $route->name : $route->name . '.' . $method;
                }
            }
        }

        $taken = [];

        foreach ($candidates as $methods) {
            foreach ($methods as $candidate) {
                $taken[$candidate] = ($taken[$candidate] ?? 0) + 1;
            }
        }

        $ids = [];
        $numbers = [];

        foreach ($candidates as $index => $methods) {
            foreach ($methods as $method => $candidate) {
                if (($taken[$candidate] ?? 0) > 1) {
                    $numbers[$candidate] = ($numbers[$candidate] ?? 0) + 1;
                    $candidate .= '.' . $numbers[$candidate];
                }

                $ids[$index][$method] = $candidate;
            }
        }

        return $ids;
    }

    /**
     * The schemas of components: every class but a request class whose fields are not all the body — its body is
     * a schema of those fields, and it is no schema of its own — unless a response is that class too.
     *
     * @param array<class-string, true> $requests
     * @param array<int, object>        $responses the responses the operations give, by object id
     *
     * @return array<string, AbstractSchema>
     */
    private static function schemas(SchemaRegistry $registry, array $requests, ErrorResponses $errors, array $responses): array
    {
        $hidden = [];

        foreach (array_keys($requests) as $class) {
            if (!OperationBuilder::isWholeBody($class)) {
                $hidden[spl_object_id($registry->schemaOf($class))] = true;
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
            ],
            static fn(Response $response): bool => isset($responses[spl_object_id($response)]),
        );
    }
}
