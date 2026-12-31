<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertHttp\Answers;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use EugeneErg\AssertHttp\Attributes\Responds;
use EugeneErg\AssertHttp\Failures;
use EugeneErg\AssertHttp\Fields;
use EugeneErg\AssertHttp\Files;
use EugeneErg\AssertHttp\Problems\Problem;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;

/**
 * An action — a method of a controller or a closure — as the document needs it: the request it takes, what it
 * answers, its tag and its PHPDoc. All of it is of the action and nothing of a router, so an adapter of any
 * framework reads it here and adds what its router knows.
 *
 *     $action = ActionDescription::of($method, $replies, $reader->consumes(), $writer->produces());
 *
 *     if ($action !== null) { // one of ours: now its access is worth reading
 *         array_push($routes, ...$action->routes($paths, $methods, $name, $patterns, $access));
 *     }
 */
final readonly class ActionDescription
{
    /**
     * @param null|class-string         $request   the class with #[FromRequest] the action takes
     * @param list<string>              $consumes  the media types the request is read in
     * @param list<ResponseDescription> $responses
     * @param list<string>              $tags
     */
    private function __construct(
        public ?string $request,
        public array $consumes,
        public array $responses,
        public array $tags,
        public ?string $summary,
        public ?string $description,
    ) {}

    /**
     * @param list<class-string> $replies  what the framework answers with by itself, as Answers::of() takes it
     * @param list<string>       $consumes the media types the adapter reads: multipart/form-data goes to a request
     *                                     with a file and to no other
     * @param string             $produces the media type the adapter writes a class in
     *
     * @return null|self null for an action that declares no answer: its route is not of this library
     *
     * @throws LogicException a return type that may be null, or a failure without its status
     */
    public static function of(ReflectionFunctionAbstract $action, array $replies, array $consumes, string $produces): ?self
    {
        $answers = Answers::of($action, $replies);

        if ($answers === []) {
            return null;
        }

        $request = self::request($action);
        $docblock = Docblock::of($action);

        return new self(
            $request,
            $request !== null && Files::taken($request)
                ? ['multipart/form-data']
                : array_values(array_diff($consumes, ['multipart/form-data'])),
            self::responses($answers, $action, $produces),
            $action instanceof ReflectionMethod ? [self::tag($action)] : [],
            $docblock->summary,
            $docblock->description,
        );
    }

    /**
     * The routes that call the action: one for each path, alike but for the variables of it.
     *
     * @param list<string>          $paths    templates of OpenAPI: a route with an optional variable has two
     * @param list<string>          $methods  in small letters, at least one; HEAD beside GET is left out, as every
     *                                        GET answers it
     * @param array<string, string> $patterns the whole patterns of PCRE of the variables of the route, by name: each
     *                                        path takes those of its own variables
     * @param null|Access           $access   null for a route open to anyone
     * @param list<string>          $remarks  what the adapter has to add to the description, a paragraph each
     *
     * @return list<RouteDescription>
     *
     * @throws InvalidArgumentException a route RouteDescription refuses
     */
    public function routes(
        array $paths,
        array $methods,
        ?string $name,
        array $patterns,
        ?Access $access,
        ErrorFormat $errors = ErrorFormat::Problem,
        array $remarks = [],
    ): array {
        $methods = \in_array('get', $methods, true) ? array_values(array_diff($methods, ['head'])) : $methods;
        $paragraphs = $this->description === null ? $remarks : [$this->description, ...$remarks];
        $description = $paragraphs === [] ? null : implode("\n\n", $paragraphs);

        return array_map(fn(string $path): RouteDescription => new RouteDescription(
            $path,
            $methods,
            $name,
            $this->request,
            $this->consumes,
            array_filter(
                $patterns,
                static fn(string $variable): bool => str_contains($path, '{' . $variable . '}'),
                ARRAY_FILTER_USE_KEY,
            ),
            $this->responses,
            $access,
            $errors,
            $this->tags,
            summary: $this->summary,
            description: $description,
        ), $paths);
    }

    /**
     * @return null|class-string
     */
    private static function request(ReflectionFunctionAbstract $action): ?string
    {
        foreach ($action->getParameters() as $parameter) {
            foreach (Fields::names($parameter->getType()) as $name) {
                if (class_exists($name) && (new ReflectionClass($name))->getAttributes(FromRequest::class) !== []) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * The answers, and a Problem for each status the failures in @throws have.
     *
     * @param list<Responds> $answers
     *
     * @return list<ResponseDescription>
     *
     * @throws LogicException a failure without its status
     */
    private static function responses(array $answers, ReflectionFunctionAbstract $action, string $produces): array
    {
        $responses = array_map(
            static fn(Responds $answer): ResponseDescription => new ResponseDescription(
                $answer->status,
                $answer->class,
                $answer->class === null ? null : $produces,
            ),
            $answers,
        );

        foreach (array_unique(array_map(Failures::status(...), Failures::of($action))) as $status) {
            $responses[] = new ResponseDescription($status, Problem::class, 'application/problem+json');
        }

        return $responses;
    }

    /**
     * The name of the controller without "Controller", unless nothing else is in it.
     */
    private static function tag(ReflectionMethod $action): string
    {
        $name = $action->getDeclaringClass()->getShortName();
        $tag = str_ends_with($name, 'Controller') ? substr($name, 0, -\strlen('Controller')) : $name;

        return $tag === '' ? $name : $tag;
    }
}
