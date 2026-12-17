<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Http;

use EugeneErg\AssertOpenApi\Http\SecuritySchemes;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\In;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\Scheme as ApiKeyScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BasicHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\MutualTlsSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\OpenIdConnectSecurityScheme;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(SecuritySchemes::class)]
final class SecuritySchemesTest extends TestCase
{
    public function testSchemes(): void
    {
        $tls = new MutualTlsSecurityScheme();

        self::assertEquals([
            'bearer' => new BearerHttpSecurityScheme('JWT', 'A token'),
            'plain' => new BearerHttpSecurityScheme(),
            'basic' => new BasicHttpSecurityScheme(),
            'key' => new ApiKeyScheme('X-Api-Key', In::Header),
            'oidc' => new OpenIdConnectSecurityScheme('https://example.com/.well-known/openid-configuration'),
            'tls' => $tls,
        ], SecuritySchemes::of([
            'bearer' => ['type' => 'bearer', 'format' => 'JWT', 'description' => 'A token'],
            'plain' => ['type' => 'bearer'],
            'basic' => ['type' => 'basic'],
            'key' => ['type' => 'apiKey', 'name' => 'X-Api-Key', 'in' => 'header'],
            'oidc' => ['type' => 'openIdConnect', 'url' => 'https://example.com/.well-known/openid-configuration'],
            'tls' => $tls,
        ]));
    }

    /**
     * @param array<string, mixed> $scheme
     */
    #[DataProvider('provideRefusedCases')]
    public function testRefused(array $scheme, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));

        SecuritySchemes::of(['s' => $scheme]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideRefusedCases(): iterable
    {
        $types = 'The security scheme "s" is of type "bearer", "basic", "apiKey" or "openIdConnect"; give another kind as an object.';

        yield 'no type' => [[], $types];

        yield 'another type' => [['type' => 'oauth2'], $types];

        yield 'a key without a name' => [['type' => 'apiKey', 'in' => 'header'], 'The security scheme "s" has a name, a string.'];

        yield 'a key of an empty name' => [['type' => 'apiKey', 'name' => '', 'in' => 'header'], 'The security scheme "s" has a name, a string.'];

        yield 'a key nowhere' => [['type' => 'apiKey', 'name' => 'k', 'in' => 'body'], 'The security scheme "s" is in "query", "header" or "cookie".'];

        yield 'a key without in' => [['type' => 'apiKey', 'name' => 'k'], 'The security scheme "s" has a in, a string.'];

        yield 'OpenID Connect without its url' => [['type' => 'openIdConnect'], 'The security scheme "s" has a url, a string.'];

        yield 'a description not a string' => [['type' => 'basic', 'description' => 1], 'The security scheme "s" has a description, a string.'];
    }
}
