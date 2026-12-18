<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Rule;
use EugeneErg\OpenApi\Version;

/**
 * Describes the data a rule accepts as an OpenAPI schema.
 *
 * What JSON Schema has no word for (a callback, a class, a comparison of two fields) stays
 * out of the schema and is listed in the export, so nothing is lost silently.
 */
final readonly class SchemaExporter
{
    /**
     * @param bool $examples an example of each pattern of a string, the simplest string it matches; off, as an example
     *                       in a published schema is read as a promise of the API
     */
    public function __construct(
        private bool $examples = false,
    ) {}

    public function export(Rule $rule): Export
    {
        $shape = new Shape();
        $collector = new Collector();
        $collector->visit($rule, $shape, new Scope());

        $builder = new SchemaBuilder($collector->classes, Version::V310, $this->examples);
        $schema = $builder->build($shape);
        $components = [];

        foreach ($builder->classes as $class => $component) {
            $components[Collector::name($class)] = $component;
        }

        return new Export($schema, $collector->unexpressed, $components, $collector->notes);
    }
}
