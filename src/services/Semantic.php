<?php

namespace webdna\typesensesync\services;

use craft\base\Component;

/**
 * Search by meaning (semantic search spec, 1.3.0).
 *
 * @since 1.3.0
 */
class Semantic extends Component
{
    /**
     * The plugin's tuned distance threshold per built-in model, model name → distance (BR-12).
     * A built-in model not listed here, and every provider model, has no default. Set from St
     * Monica's replay (task 6.1); public because the real-model tests read it.
     *
     * @var array<string, float>
     */
    public const THRESHOLDS = [];
}
