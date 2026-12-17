<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertHttp\Problems\Problem;
use EugeneErg\AssertOpenApi\SchemaRegistry;
use EugeneErg\OpenApi\Components\RequestBodies\Content;
use EugeneErg\OpenApi\Components\RequestBodies\Contents;
use EugeneErg\OpenApi\Components\Responses\Response;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Array\Schema as ArraySchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Properties;
use EugeneErg\OpenApi\Components\Schemas\Object\Property;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use EugeneErg\OpenApi\Components\Schemas\String\Strings;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schema as UntypedSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;

/**
 * The responses every operation may give without declaring them: the body that cannot be read (400), the rules
 * it breaks (422), the caller who is not let in (401) or is refused (403). Each is one object, declared once in
 * components.responses and referred to by every operation.
 *
 * The bodies of 400 and 422 are what the adapters write: the Problem of eugene-erg/assert-http, its schema made of
 * the class like any other; for 422 its errors are there always. The 401 and 403 have no content: their bodies
 * are written by the framework, in a format of its own.
 */
final readonly class ErrorResponses
{
    public const string PROBLEM = 'application/problem+json';

    public Response $badRequest;

    public Response $validationFailed;

    public Response $laravelValidationFailed;

    public Response $laravelBadRequest;

    public Response $unauthorized;

    public Response $forbidden;

    /** The schema of the native body of Laravel's validation errors: {message, errors: {path: [messages]}}. */
    public ObjectSchema $laravelErrors;

    public function __construct(SchemaRegistry $registry)
    {
        $problem = $registry->schemaOf(Problem::class);

        $this->badRequest = new Response(
            description: 'The request cannot be read.',
            content: self::content(self::PROBLEM, $problem),
        );
        $this->validationFailed = new Response(
            description: 'The request breaks the rules of its fields.',
            content: self::content(self::PROBLEM, new UntypedSchema(allOf: new Schemas(
                $problem,
                new ObjectSchema(required: new Strings('errors')),
            ))),
        );
        $this->laravelErrors = new ObjectSchema(properties: new Properties(
            message: new Property(new StringSchema(), required: true),
            errors: new Property(new ObjectSchema(additionalProperties: new ArraySchema(items: new StringSchema())), required: true),
        ));
        $this->laravelValidationFailed = new Response(
            description: 'The request breaks the rules of its fields.',
            content: self::content('application/json', $this->laravelErrors),
        );
        $this->laravelBadRequest = new Response(
            description: 'The request cannot be read.',
            content: self::content('application/json', new ObjectSchema(properties: new Properties(
                message: new Property(new StringSchema(), required: true),
            ))),
        );
        $this->unauthorized = new Response(description: 'The caller is not authenticated.');
        $this->forbidden = new Response(description: 'The caller may not do this.');
    }

    /**
     * The 400 of the format the route answers in: Laravel writes its own exception as {message}.
     */
    public function badRequest(ErrorFormat $format): Response
    {
        return match ($format) {
            ErrorFormat::Problem => $this->badRequest,
            ErrorFormat::Laravel => $this->laravelBadRequest,
        };
    }

    /**
     * The 422 of the format the route answers in.
     */
    public function validationFailed(ErrorFormat $format): Response
    {
        return match ($format) {
            ErrorFormat::Problem => $this->validationFailed,
            ErrorFormat::Laravel => $this->laravelValidationFailed,
        };
    }

    private static function content(string $mediaType, AbstractSchema $schema): Contents
    {
        return new Contents(...[$mediaType => new Content(schema: $schema)]);
    }
}
