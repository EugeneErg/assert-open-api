<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Exceptions\OpenapiExceptionInterface;
use EugeneErg\OpenApi\Reader;
use EugeneErg\OpenApi\Serialization\DecoderInterface;
use EugeneErg\OpenApi\Serialization\JsonEncoder;
use EugeneErg\OpenApi\Version;
use JsonException;
use stdClass;

/**
 * The document of the routes laid into an older document of the same API — one another generator writes, or a
 * hand — while an application moves to Assert a controller at a time. The older one is the base: every operation
 * the routes describe replaces the one of the base at its path and method, and the rest of the base stays as it is.
 *
 *     $merged = (new DocumentMerger())->merge($document, file_get_contents('legacy.yaml'), new YamlDecoder());
 *     file_put_contents('openapi.yaml', $merged->encode(new YamlEncoder()));
 *
 * The two are merged as trees, so the base changes only where the routes replace it; the result is then read back
 * whole, and a broken reference is an error rather than a document that lies.
 *
 * - A path is one path whatever its variables are named: `/orders/{id}` replaces `/orders/{order}`. While the base
 *   keeps other methods there, the operations of the routes stand under its path, their parameters of the path
 *   named as it names them — a name never travels, the place in the path does.
 * - The parameters and the servers of a path item of the base, and its global `security`, are moved into its own
 *   operations: they would apply to the operations of the routes too.
 * - A component of the base nothing needs once its operations are replaced is left out; one that is still needed
 *   and differs from the one of the routes of the same name is an error, as is an operationId of both.
 * - info and the version are the routes'; a base of another version of OpenAPI is an error. Servers are the routes'
 *   first, then those of the base; tags and security schemes are joined.
 */
final readonly class DocumentMerger
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace', 'query'];

    /**
     * @throws MergeException
     */
    public function merge(Document $document, string $base, DecoderInterface $decoder): MergedDocument
    {
        $ours = self::object((new Builder(...['openapi.json' => $document->openapi]))->prepareToSave()['openapi.json'] ?? null);

        try {
            $tree = $decoder->decode($base);
        } catch (OpenapiExceptionInterface $exception) {
            throw new MergeException('base', $exception->getMessage());
        }

        self::assertVersion($ours, $tree);
        self::assertDialect($tree);
        self::pushDownSecurity($tree);

        $replaced = [];
        $warnings = [];
        $before = [];

        // what the base needed before: its operations, its webhooks
        self::reach(self::object($tree->paths ?? null), $tree, $before);
        self::reach($tree->webhooks ?? null, $tree, $before);

        /** @var list<mixed> $roots what of the base stays */
        $roots = [$tree->webhooks ?? null];

        /** @var array<string, string> $operations the operationIds the base keeps, with where */
        $operations = [];

        /** @var array<string, stdClass> $kept */
        $kept = [];
        $paths = self::paths($tree, self::object($ours->paths ?? null), $replaced, $warnings, $roots, $operations, $kept);
        $kept['webhooks'] = self::object($tree->webhooks ?? null);

        // a component nothing needed is kept as it is, and so is what it needs
        foreach (get_object_vars(self::object($tree->components ?? null)) as $kind => $items) {
            foreach (array_keys(get_object_vars(self::object($items))) as $name) {
                if (!isset($before[$kind . '/' . $name])) {
                    $roots[] = self::object($items)->{$name};
                }
            }
        }

        $after = [];
        self::reach($roots, $tree, $after);
        $components = self::object($tree->components ?? null);

        foreach (array_keys(array_diff_key($before, $after)) as $id) {
            [$kind, $name] = explode('/', $id, 2) + ['', ''];
            unset(self::object($components->{$kind} ?? null)->{$name});
            $replaced[] = 'components.' . $kind . '.' . $name;
        }

        // a kind of component whose every one is gone is gone too
        $components = (object) array_filter(
            get_object_vars($components),
            static fn(mixed $items): bool => get_object_vars(self::object($items)) !== [],
        );

        self::assertOperationIds(self::object($ours->paths ?? null), $operations);
        self::mergeComponents($components, self::object($ours->components ?? null), $tree, $kept, $document);

        return new MergedDocument(self::validated(self::root($ours, $tree, $paths, $components)), $replaced, $warnings);
    }

    /**
     * @throws MergeException
     */
    private static function assertVersion(stdClass $ours, stdClass $tree): void
    {
        $version = \is_string($tree->openapi ?? null) ? Version::tryFrom($tree->openapi) : null;
        $own = Version::from(\is_string($ours->openapi ?? null) ? $ours->openapi : '');

        if ($version === null) {
            throw new MergeException('base.openapi', 'The base is no document of OpenAPI 3 this package reads.');
        }

        if ($version->featureSet() !== $own->featureSet()) {
            throw new MergeException('base.openapi', \sprintf(
                'The base is of OpenAPI %s and the routes of %s: convert the base, or write the routes in its version.',
                $version->value,
                $own->value,
            ));
        }
    }

    /**
     * The schemas of the routes are of the dialect of OpenAPI; a base that names another one would read them in it.
     *
     * @throws MergeException
     */
    private static function assertDialect(stdClass $tree): void
    {
        $dialect = $tree->jsonSchemaDialect ?? null;

        if ($dialect !== null && (!\is_string($dialect) || preg_match('{^https://spec\.openapis\.org/oas/3\.\d+/dialect/}', $dialect) !== 1)) {
            throw new MergeException('base.jsonSchemaDialect', 'The base reads its schemas in a dialect of its own; the schemas of the routes are of the dialect of OpenAPI.');
        }
    }

    /**
     * The global `security` of the base applies to every operation without one of its own — to the operations of
     * the routes too. It becomes the security of each operation of the base that has none.
     */
    private static function pushDownSecurity(stdClass $tree): void
    {
        if (!isset($tree->security)) {
            return;
        }

        foreach (get_object_vars(self::object($tree->paths ?? null)) as $item) {
            foreach (self::METHODS as $method) {
                $operation = self::object($item)->{$method} ?? null;

                if ($operation instanceof stdClass && !isset($operation->security)) {
                    $operation->security = self::copy($tree->security);
                }
            }
        }

    }

    /**
     * The paths of the base with the operations of the routes in them, then the paths of the routes the base has
     * not.
     *
     * @param list<string>            $replaced
     * @param list<string>            $warnings
     * @param list<mixed>             $roots
     * @param array<string, string>   $operations
     * @param array<string, stdClass> $kept       the operations the base keeps, by `GET /path`
     */
    private static function paths(
        stdClass $tree,
        stdClass $ours,
        array &$replaced,
        array &$warnings,
        array &$roots,
        array &$operations,
        array &$kept,
    ): stdClass {
        $byTemplate = [];

        foreach (array_keys(get_object_vars($ours)) as $key) {
            $byTemplate[self::template((string) $key)] = (string) $key;
        }

        $result = new stdClass();
        $taken = [];

        foreach (get_object_vars(self::object($tree->paths ?? null)) as $key => $item) {
            $key = (string) $key;
            $ourKey = $byTemplate[self::template($key)] ?? null;
            $item = self::object($item);

            if ($ourKey === null) {
                $result->{$key} = $item;
                $roots[] = $item;
                self::collectOperations($item, $key, $operations, $kept);

                continue;
            }

            $taken[$ourKey] = true;
            $ourItem = self::object($ours->{$ourKey});
            $methods = [];

            foreach (self::METHODS as $method) {
                if (isset($item->{$method})) {
                    if (isset($ourItem->{$method})) {
                        $replaced[] = strtoupper($method) . ' ' . $key;
                    } else {
                        $methods[] = $method;
                    }
                }
            }

            if ($methods === []) {
                $result->{$ourKey} = $ourItem;

                continue;
            }

            $joined = self::joined($item, $methods, $ourItem, $ourKey, $key, $tree, $warnings);
            $result->{$key} = $joined;

            // of the base there, only its own operations: the others are the routes'
            foreach ($methods as $method) {
                $roots[] = $joined->{$method};
            }

            self::collectOperations($joined, $key, $operations, $kept, $methods);
        }

        foreach (get_object_vars($ours) as $key => $item) {
            if (!isset($taken[$key])) {
                $result->{$key} = $item;
            }
        }

        return $result;
    }

    /**
     * A path item of the base that keeps some operations, with the operations of the routes in it. Its parameters
     * and servers go into its own operations first: they would apply to the operations of the routes too.
     *
     * @param list<string> $kept
     * @param list<string> $warnings
     */
    private static function joined(
        stdClass $item,
        array $kept,
        stdClass $ourItem,
        string $ourKey,
        string $key,
        stdClass $tree,
        array &$warnings,
    ): stdClass {
        $names = array_combine(self::variables($ourKey), self::variables($key));

        if ($ourKey !== $key) {
            $warnings[] = \sprintf(
                'The routes have %s where the base has %s: while the base keeps %s there, the operations of the '
                . 'routes stand under its path, their variables named as the base names them.',
                $ourKey,
                $key,
                implode(', ', array_map('strtoupper', $kept)),
            );
        }

        $result = new stdClass();

        foreach (get_object_vars($item) as $field => $value) {
            if ($field === 'parameters' || $field === 'servers') {
                continue;
            }

            if (isset($ourItem->{$field})) {
                $result->{$field} = self::renamed(self::object($ourItem->{$field}), $names);
            } elseif (isset(array_flip($kept)[$field])) {
                $result->{$field} = self::pushedDown(self::object($value), $item, $tree);
            } else {
                $result->{$field} = $value;
            }
        }

        foreach (self::METHODS as $method) {
            if (isset($ourItem->{$method}) && !isset($result->{$method})) {
                $result->{$method} = self::renamed(self::object($ourItem->{$method}), $names);
            }
        }

        return $result;
    }

    /**
     * An operation of the base with the parameters and the servers of its path item: its own parameters win.
     */
    private static function pushedDown(stdClass $operation, stdClass $item, stdClass $tree): stdClass
    {
        $operation = self::object(self::copy($operation));
        $shared = \is_array($item->parameters ?? null) ? $item->parameters : [];

        if ($shared !== []) {
            $own = \is_array($operation->parameters ?? null) ? $operation->parameters : [];
            $names = [];

            foreach ($own as $parameter) {
                $names[self::parameterKey($parameter, $tree)] = true;
            }

            $operation->parameters = [...array_values(array_filter(
                $shared,
                static fn(mixed $parameter): bool => !isset($names[self::parameterKey($parameter, $tree)]),
            )), ...$own];
        }

        if (isset($item->servers) && !isset($operation->servers)) {
            $operation->servers = $item->servers;
        }

        return $operation;
    }

    /**
     * The name and the place of a parameter, through its reference.
     */
    private static function parameterKey(mixed $parameter, stdClass $tree): string
    {
        $parameter = self::object($parameter);

        if (\is_string($parameter->{'$ref'} ?? null) && str_starts_with($parameter->{'$ref'}, '#/components/parameters/')) {
            $name = self::unescape(substr($parameter->{'$ref'}, \strlen('#/components/parameters/')));
            $parameter = self::object(self::object(self::object($tree->components ?? null)->parameters ?? null)->{$name} ?? null);
        }

        return serialize([$parameter->name ?? null, $parameter->in ?? null]);
    }

    /**
     * An operation of the routes whose parameters of the path are named as the base names its variables.
     *
     * @param array<string, string> $names
     */
    private static function renamed(stdClass $operation, array $names): stdClass
    {
        $operation = self::object(self::copy($operation));

        foreach (\is_array($operation->parameters ?? null) ? $operation->parameters : [] as $parameter) {
            $parameter = self::object($parameter);

            if (($parameter->in ?? null) === 'path' && \is_string($parameter->name ?? null)) {
                $parameter->name = $names[$parameter->name] ?? $parameter->name;
            }
        }

        return $operation;
    }

    /**
     * @param array<string, string>   $operations
     * @param array<string, stdClass> $kept
     * @param null|list<string>       $methods    the methods kept; all of them when null
     */
    private static function collectOperations(
        stdClass $item,
        string $path,
        array &$operations,
        array &$kept,
        ?array $methods = null,
    ): void {
        foreach ($methods ?? self::METHODS as $method) {
            $operation = $item->{$method} ?? null;

            if ($operation instanceof stdClass) {
                $kept[strtoupper($method) . ' ' . $path] = $operation;
                self::operationIds($operation, strtoupper($method) . ' ' . $path, $operations);
            }
        }
    }

    /**
     * The operationIds of an operation and of the operations of its callbacks.
     *
     * @param array<string, string> $operations
     */
    private static function operationIds(mixed $node, string $where, array &$operations): void
    {
        if ($node instanceof stdClass) {
            if (\is_string($node->operationId ?? null) && isset($node->responses)) {
                $operations[$node->operationId] ??= $where;
            }

            foreach (get_object_vars($node) as $value) {
                self::operationIds($value, $where, $operations);
            }
        } elseif (\is_array($node)) {
            foreach ($node as $value) {
                self::operationIds($value, $where, $operations);
            }
        }
    }

    /**
     * @param array<string, string> $operations
     *
     * @throws MergeException
     */
    private static function assertOperationIds(stdClass $ours, array $operations): void
    {
        foreach (get_object_vars($ours) as $path => $item) {
            foreach (self::METHODS as $method) {
                $id = self::object(self::object($item)->{$method} ?? null)->operationId ?? null;

                if (\is_string($id) && isset($operations[$id])) {
                    throw new MergeException(\sprintf('paths.%s.%s', $path, $method), \sprintf(
                        'The operationId "%s" is also of %s, which the base keeps: rename the route, or move that '
                        . 'operation too.',
                        $id,
                        $operations[$id],
                    ));
                }
            }
        }
    }

    /**
     * The components of the routes beside those of the base: one of a name the base has is the same, or an error.
     *
     * @param array<string, stdClass> $kept
     *
     * @throws MergeException
     */
    private static function mergeComponents(
        stdClass $components,
        stdClass $ours,
        stdClass $tree,
        array $kept,
        Document $document,
    ): void {
        foreach (get_object_vars($ours) as $kind => $items) {
            $kind = (string) $kind;
            $target = self::object($components->{$kind} ?? null);
            $components->{$kind} = $target;

            foreach (get_object_vars(self::object($items)) as $name => $value) {
                $name = (string) $name;

                if (!isset($target->{$name})) {
                    $target->{$name} = $value;
                } elseif (self::canonical($target->{$name}) !== self::canonical($value)) {
                    throw new MergeException(
                        \sprintf('components.%s.%s', $kind, $name),
                        self::conflict($kind, $name, $tree, $kept, $document),
                    );
                }
            }
        }
    }

    /**
     * What keeps a component of the base, and how to part it from the one of the routes.
     *
     * @param array<string, stdClass> $kept
     */
    private static function conflict(string $kind, string $name, stdClass $tree, array $kept, Document $document): string
    {
        $holders = [];

        foreach ($kept as $where => $operation) {
            $seen = [];
            self::reach($operation, $tree, $seen);

            if (isset($seen[$kind . '/' . $name])) {
                $holders[] = $where;
            }
        }

        $class = $kind === 'schemas' ? $document->classes[$name] ?? null : null;

        return \sprintf(
            'The base keeps another %s "%s"%s, and the routes bring their own%s: %s',
            $kind,
            $name,
            $holders === [] ? '' : ' for ' . implode(', ', $holders),
            $class === null ? '' : ' from ' . $class,
            $class === null
                ? 'rename one of them.'
                : \sprintf('name it otherwise with #[SchemaName] on %s, or move those operations too.', $class),
        );
    }

    /**
     * The document: the version and info of the routes, the rest of the base in its order.
     *
     * @throws MergeException
     */
    private static function root(stdClass $ours, stdClass $tree, stdClass $paths, stdClass $components): stdClass
    {
        $root = new stdClass();
        $root->openapi = $ours->openapi;
        $root->info = $ours->info;
        $merged = [
            'servers' => self::servers($ours, $tree),
            'paths' => $paths,
            'components' => $components,
            'tags' => self::tags($ours, $tree),
        ];

        foreach (get_object_vars($tree) as $field => $value) {
            // the global security of the base went into its operations
            if ($field !== 'openapi' && $field !== 'info' && $field !== 'security') {
                $root->{$field} = \array_key_exists($field, $merged) ? $merged[$field] : $value;
            }
        }

        foreach ($merged as $field => $value) {
            if (!isset($root->{$field}) && ($value instanceof stdClass ? get_object_vars($value) !== [] : $value !== [])) {
                $root->{$field} = $value;
            }
        }

        foreach (['servers', 'tags'] as $field) {
            if (($root->{$field} ?? null) === []) {
                unset($root->{$field});
            }
        }

        return $root;
    }

    /**
     * @return list<mixed>
     */
    private static function servers(stdClass $ours, stdClass $tree): array
    {
        $result = \is_array($ours->servers ?? null) ? $ours->servers : [];
        $urls = [];

        foreach ($result as $server) {
            $urls[serialize(self::object($server)->url ?? null)] = true;
        }

        foreach (\is_array($tree->servers ?? null) ? $tree->servers : [] as $server) {
            if (!isset($urls[serialize(self::object($server)->url ?? null)])) {
                $result[] = $server;
            }
        }

        return array_values($result);
    }

    /**
     * The tags of the base, then those of the routes it has not: a tag of the routes has its name alone.
     *
     * @return list<mixed>
     */
    private static function tags(stdClass $ours, stdClass $tree): array
    {
        $result = \is_array($tree->tags ?? null) ? array_values($tree->tags) : [];
        $names = [];

        foreach ($result as $tag) {
            $names[serialize(self::object($tag)->name ?? null)] = true;
        }

        foreach (\is_array($ours->tags ?? null) ? $ours->tags : [] as $tag) {
            if (!isset($names[serialize(self::object($tag)->name ?? null)])) {
                $result[] = $tag;
            }
        }

        return $result;
    }

    /**
     * The merged document read back whole: a reference that leads nowhere is an error here, not in a client.
     *
     * @throws MergeException
     */
    private static function validated(stdClass $root): stdClass
    {
        try {
            Reader::read((new JsonEncoder())->encode($root), strict: false);
        } catch (JsonException|OpenapiExceptionInterface $exception) {
            throw new MergeException('merged document', $exception->getMessage());
        }

        return $root;
    }

    /**
     * Marks every component a node needs: by `$ref`, by the name of a security scheme in a requirement, by a schema
     * of a discriminator mapping — and what those need in turn.
     *
     * @param array<string, true> $seen
     */
    private static function reach(mixed $node, stdClass $tree, array &$seen): void
    {
        if (\is_array($node)) {
            foreach ($node as $value) {
                self::reach($value, $tree, $seen);
            }

            return;
        }

        if (!$node instanceof stdClass) {
            return;
        }

        foreach (get_object_vars($node) as $key => $value) {
            if ($key === '$ref' && \is_string($value)) {
                self::visit($value, $tree, $seen);
            } elseif ($key === 'security' && \is_array($value)) {
                foreach ($value as $requirement) {
                    foreach (array_keys(get_object_vars(self::object($requirement))) as $scheme) {
                        self::visit('#/components/securitySchemes/' . self::escape((string) $scheme), $tree, $seen);
                    }
                }
            } elseif ($key === 'discriminator') {
                $discriminator = self::object($value);

                foreach ([...array_values(get_object_vars(self::object($discriminator->mapping ?? null))), $discriminator->defaultMapping ?? null] as $target) {
                    if (\is_string($target)) {
                        self::visit(str_contains($target, '#') ? $target : '#/components/schemas/' . self::escape($target), $tree, $seen);
                    }
                }
            }

            self::reach($value, $tree, $seen);
        }
    }

    /**
     * @param array<string, true> $seen
     */
    private static function visit(string $ref, stdClass $tree, array &$seen): void
    {
        if (preg_match('{^#/components/([^/]+)/([^/]+)}', $ref, $match) !== 1) {
            return;
        }

        $kind = self::unescape($match[1]);
        $name = self::unescape($match[2]);

        if (isset($seen[$kind . '/' . $name])) {
            return;
        }

        $seen[$kind . '/' . $name] = true;
        self::reach(self::object(self::object($tree->components ?? null)->{$kind} ?? null)->{$name} ?? null, $tree, $seen);
    }

    private static function template(string $path): string
    {
        return (string) preg_replace('{\{[^{}/]*\}}', '{}', $path);
    }

    /**
     * @return list<string>
     */
    private static function variables(string $path): array
    {
        preg_match_all('{\{([^{}/]*)\}}', $path, $matches);

        return $matches[1];
    }

    private static function canonical(mixed $value): string
    {
        return serialize(self::sorted($value));
    }

    private static function sorted(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map(self::sorted(...), $value);
        }

        if (!$value instanceof stdClass) {
            return $value;
        }

        $fields = array_map(self::sorted(...), get_object_vars($value));
        ksort($fields);

        return (object) $fields;
    }

    private static function copy(mixed $value): mixed
    {
        return unserialize(serialize($value));
    }

    private static function object(mixed $value): stdClass
    {
        return $value instanceof stdClass ? $value : new stdClass();
    }

    private static function escape(string $name): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    private static function unescape(string $name): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $name);
    }
}
