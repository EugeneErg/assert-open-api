<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Components\SecuritySchemes\AbstractSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\In;
use EugeneErg\OpenApi\Components\SecuritySchemes\ApiKeySecurity\Scheme as ApiKeyScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BasicHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\BearerHttpSecurityScheme;
use EugeneErg\OpenApi\Components\SecuritySchemes\OpenIdConnectSecurityScheme;
use InvalidArgumentException;

/**
 * The security schemes of a document as a configuration of an application gives them (security.yaml, config/*.php):
 *
 *     ['bearer' => ['type' => 'bearer', 'format' => 'JWT'],
 *      'basic' => ['type' => 'basic'],
 *      'key' => ['type' => 'apiKey', 'name' => 'X-Api-Key', 'in' => 'header'],
 *      'oidc' => ['type' => 'openIdConnect', 'url' => 'https://example.com/.well-known/openid-configuration']]
 *
 * Each may have a description. A scheme of another kind (OAuth 2 and its flows, mutual TLS) is given as an object.
 */
final class SecuritySchemes
{
    /**
     * @param array<string, AbstractSecurityScheme|array<string, mixed>> $schemes
     *
     * @return array<string, AbstractSecurityScheme>
     *
     * @throws InvalidArgumentException a scheme of no known type, or without what its type needs
     */
    public static function of(array $schemes): array
    {
        $result = [];

        foreach ($schemes as $name => $scheme) {
            $result[$name] = $scheme instanceof AbstractSecurityScheme ? $scheme : self::scheme($name, $scheme);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $scheme
     *
     * @throws InvalidArgumentException
     */
    private static function scheme(string $name, array $scheme): AbstractSecurityScheme
    {
        $description = self::string($name, $scheme, 'description', false);

        return match ($scheme['type'] ?? null) {
            'bearer' => new BearerHttpSecurityScheme(self::string($name, $scheme, 'format', false), $description),
            'basic' => new BasicHttpSecurityScheme($description),
            'apiKey' => new ApiKeyScheme(
                (string) self::string($name, $scheme, 'name', true),
                In::tryFrom((string) self::string($name, $scheme, 'in', true)) ?? throw new InvalidArgumentException(\sprintf(
                    'The security scheme "%s" is in "query", "header" or "cookie".',
                    $name,
                )),
                $description,
            ),
            'openIdConnect' => new OpenIdConnectSecurityScheme((string) self::string($name, $scheme, 'url', true), $description),
            default => throw new InvalidArgumentException(\sprintf(
                'The security scheme "%s" is of type "bearer", "basic", "apiKey" or "openIdConnect"; give another kind as an object.',
                $name,
            )),
        };
    }

    /**
     * @param array<string, mixed> $scheme
     *
     * @return ($required is true ? string : null|string)
     *
     * @throws InvalidArgumentException
     */
    private static function string(string $name, array $scheme, string $key, bool $required): ?string
    {
        $value = $scheme[$key] ?? null;

        if ($value === null && !$required) {
            return null;
        }

        if (!\is_string($value) || $value === '') {
            throw new InvalidArgumentException(\sprintf('The security scheme "%s" has a %s, a string.', $name, $key));
        }

        return $value;
    }
}
