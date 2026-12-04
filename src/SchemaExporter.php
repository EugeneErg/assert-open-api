<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Rule;

/**
 * Describes the data a rule accepts as an OpenAPI schema.
 *
 * What JSON Schema has no word for (a callback, a class, a comparison of two fields) stays
 * out of the schema and is listed in the export, so nothing is lost silently.
 */
final readonly class SchemaExporter
{
    public function export(Rule $rule): Export
    {
        $shape = new Shape();
        $collector = new Collector();
        $collector->visit($rule, $shape, new Scope());

        return new Export((new SchemaBuilder())->build($shape), $collector->unexpressed);
    }
}
