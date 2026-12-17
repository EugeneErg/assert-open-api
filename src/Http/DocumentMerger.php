<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Builder;
use EugeneErg\OpenApi\Exceptions\OpenapiExceptionInterface;
use EugeneErg\OpenApi\Reader;
use EugeneErg\OpenApi\Serialization\DecoderInterface;
use EugeneErg\OpenApi\Version;
use stdClass;
use Override;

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

        /** @var array<string, array<int|string, int|string>> $before what the operations of the base needed */
        $before = [];
        self::reach($tree->paths ?? null, $tree, $before);

        /** @var list<mixed> $roots what of the base stays: its webhooks, the operations it keeps */
        $roots = [$tree->webhooks ?? null];

        /** @var array<string, string> $operations the operationIds the base keeps, with where */
        $operations = [];

        /** @var array<string, stdClass> $kept */
        $kept = [];
        $paths = self::paths($tree, self::object($ours->paths ?? null), $replaced, $warnings, $roots, $operations, $kept);
        $kept['webhooks'] = self::object($tree->webhooks ?? null);
        $components = self::object($tree->components ?? null);

        // a component no operation needed is kept as it is, and so is what it needs
        foreach (get_object_vars($components) as $kind => $items) {
            $roots[] = array_diff_key(get_object_vars(self::object($items)), $before[$kind] ?? []);
        }

        /** @var array<string, array<int|string, int|string>> $after */
        $after = [];
        self::reach($roots, $tree, $after);

        foreach ($before as $kind => $names) {
            foreach (array_diff_key($names, $after[$kind] ?? []) as $name) {
                unset(self::object($components->{$kind})->{$name});
                $replaced[] = 'components.' . $kind . '.' . $name;
            }
        }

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

        /** @var array<string, mixed> $rest the paths of the routes, each beginning with a slash */
        $rest = get_object_vars($ours);

        foreach (array_keys($rest) as $key) {
            $byTemplate[self::template($key)] = $key;
        }

        $result = new stdClass();

        /** @var array<string, mixed> $base */
        $base = get_object_vars(self::object($tree->paths ?? null));

        foreach ($base as $key => $item) {
            $ourKey = $byTemplate[self::template($key)] ?? null;
            $item = self::object($item);

            if ($ourKey === null) {
                $result->{$key} = $item;
                $roots[] = $item;
                self::collectOperations($item, $key, $operations, $kept);

                continue;
            }

            unset($rest[$ourKey]);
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

        foreach ($rest as $key => $item) {
            $result->{$key} = $item;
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
        $names = array_combine(
            array_map(static fn(string $name): string => serialize(['path', $name]), self::variables($ourKey)),
            self::variables($key),
        );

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
            if ($field !== 'parameters' && $field !== 'servers') {
                $result->{$field} = isset(array_flip($kept)[$field]) ? self::pushedDown(self::object($value), $item, $tree) : $value;
            }
        }

        // in the place of the operation of the base they replace, or after the others
        foreach (self::METHODS as $method) {
            if (isset($ourItem->{$method})) {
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
            $names = array_flip(array_map(static fn(mixed $parameter): string => self::parameterKey($parameter, $tree), $own));
            $operation->parameters = [...array_filter(
                $shared,
                static fn(mixed $parameter): bool => !isset($names[self::parameterKey($parameter, $tree)]),
            ), ...$own];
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
     * @param array<string, string> $names the names of the base, by `serialize(['path', name of the routes])`
     */
    private static function renamed(stdClass $operation, array $names): stdClass
    {
        $operation = self::object(self::copy($operation));

        foreach (\is_array($operation->parameters ?? null) ? $operation->parameters : [] as $parameter) {
            $parameter = self::object($parameter);
            $key = serialize([$parameter->in, $parameter->name]);

            if (isset($names[$key])) {
                $parameter->name = $names[$key];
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
        if (!$node instanceof stdClass) {
            return;
        }

        if (\is_string($node->operationId ?? null) && isset($node->responses)) {
            $operations[$node->operationId] = $where;
        }

        foreach (get_object_vars($node) as $value) {
            self::operationIds($value, $where, $operations);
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
            $target = self::object($components->{$kind} ?? null);
            $components->{$kind} = $target;

            foreach (get_object_vars(self::object($items)) as $name => $value) {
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
    private static function conflict(int|string $kind, int|string $name, stdClass $tree, array $kept, Document $document): string
    {
        $holders = [];

        foreach ($kept as $where => $operation) {
            $seen = [];
            self::reach($operation, $tree, $seen);

            if (isset($seen[$kind][$name])) {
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
     */
    private static function root(stdClass $ours, stdClass $tree, stdClass $paths, stdClass $components): stdClass
    {
        $root = ['openapi' => $ours->openapi, 'info' => $ours->info] + get_object_vars($tree);

        // the global security of the base went into its operations
        unset($root['security']);

        $merged = [
            'servers' => self::joinedList($ours->servers ?? null, $tree->servers ?? null, 'url'),
            'paths' => $paths,
            'components' => (object) array_filter(
                get_object_vars($components),
                static fn(mixed $items): bool => (array) $items !== [],
            ),
            'tags' => self::joinedList($tree->tags ?? null, $ours->tags ?? null, 'name'),
        ];

        foreach ($merged as $field => $value) {
            $root[$field] = $value;
        }

        // the routes always bring components: the Problem
        foreach (['servers', 'tags'] as $field) {
            if ((array) $merged[$field] === []) {
                unset($root[$field]);
            }
        }

        return (object) $root;
    }

    /**
     * Two lists of servers or of tags: the first of each url or name.
     *
     * @return list<mixed>
     */
    private static function joinedList(mixed $first, mixed $second, string $key): array
    {
        $result = [];

        foreach ([...self::items($first), ...self::items($second)] as $item) {
            $result[serialize(self::object($item)->{$key} ?? null)] ??= $item;
        }

        return array_values($result);
    }

    /**
     * @return array<mixed>
     */
    private static function items(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * The merged document read back whole: a reference that leads nowhere is an error here, not in a client.
     *
     * @throws MergeException
     */
    private static function validated(stdClass $root): stdClass
    {
        $decoder = new readonly class (self::object(self::copy($root))) implements DecoderInterface {
            public function __construct(private stdClass $root) {}

            #[Override]
            public function decode(string $content): stdClass
            {
                return $this->root;
            }
        };

        try {
            Reader::read('', $decoder, strict: false);
        } catch (OpenapiExceptionInterface $exception) {
            throw new MergeException('merged document', $exception->getMessage());
        }

        return $root;
    }

    /**
     * Marks every component a node needs: by `$ref`, by the name of a security scheme in a requirement, by a schema
     * of a discriminator mapping — and what those need in turn.
     *
     * @param array<string, array<int|string, int|string>> $seen
     */
    private static function reach(mixed $node, stdClass $tree, array &$seen): void
    {
        if ($node instanceof stdClass) {
            self::mark($node, $tree, $seen);
            $node = get_object_vars($node);
        }

        foreach (\is_array($node) ? $node : [] as $value) {
            self::reach($value, $tree, $seen);
        }
    }

    /**
     * @param array<string, array<int|string, int|string>> $seen
     */
    private static function mark(stdClass $node, stdClass $tree, array &$seen): void
    {
        if (\is_string($node->{'$ref'} ?? null)) {
            self::refer($node->{'$ref'}, $tree, $seen);
        }

        foreach (self::items($node->security ?? null) as $requirement) {
            foreach (array_keys(get_object_vars(self::object($requirement))) as $scheme) {
                self::visit('securitySchemes', $scheme, $tree, $seen);
            }
        }

        $discriminator = self::object($node->discriminator ?? null);

        foreach ([...get_object_vars(self::object($discriminator->mapping ?? null)), $discriminator->defaultMapping ?? null] as $target) {
            if (\is_string($target)) {
                str_contains($target, '#') ? self::refer($target, $tree, $seen) : self::visit('schemas', $target, $tree, $seen);
            }
        }
    }

    /**
     * @param array<string, array<int|string, int|string>> $seen
     */
    private static function refer(string $ref, stdClass $tree, array &$seen): void
    {
        if (preg_match('{^#/components/([^/]+)/([^/]+)}', $ref, $match) === 1) {
            self::visit($match[1], self::unescape($match[2]), $tree, $seen);
        }
    }

    /**
     * @param array<string, array<int|string, int|string>> $seen
     */
    private static function visit(string $kind, int|string $name, stdClass $tree, array &$seen): void
    {
        $items = self::object(self::object($tree->components ?? null)->{$kind} ?? null);

        if (!isset($items->{$name}) || isset($seen[$kind][$name])) {
            return;
        }

        $seen[$kind][$name] = $name;
        self::reach($items->{$name}, $tree, $seen);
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

    /**
     * The fields of every object in the order of their names; an object becomes an array.
     */
    private static function sorted(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            ksort($value);
        }

        return \is_array($value) ? array_map(self::sorted(...), $value) : $value;
    }

    private static function copy(mixed $value): mixed
    {
        return unserialize(serialize($value));
    }

    private static function object(mixed $value): stdClass
    {
        return $value instanceof stdClass ? $value : new stdClass();
    }

    private static function unescape(string $name): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $name);
    }
}
