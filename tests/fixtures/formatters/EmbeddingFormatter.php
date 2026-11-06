<?php

namespace webdna\typesensesync\tests\fixtures\formatters;

use webdna\typesensesync\formatters\SchemaContext;

/**
 * Declares `embedding`, the field the plugin keeps for searching by meaning (semantic TN-2).
 */
class EmbeddingFormatter extends FixtureFormatter
{
    public function schema(SchemaContext $context): array
    {
        return [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'embedding', 'type' => 'float[]', 'num_dim' => 3],
        ];
    }
}
