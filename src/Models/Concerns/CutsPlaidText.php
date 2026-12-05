<?php

namespace ClarionApp\PlaidIntegration\Models\Concerns;

use ClarionApp\PlaidIntegration\Support\BoundedText;

/**
 * Passes every Plaid-supplied string attribute through BoundedText at its
 * data-model.md length on every write path (assignment, fill, forceFill),
 * so strict MariaDB never refuses one (FR-033, research R7).
 *
 * The using model lists its bounds in textBounds().
 */
trait CutsPlaidText
{
    /** @return array<string, int> column => maximum length in characters */
    abstract protected function textBounds(): array;

    public function setAttribute($key, $value)
    {
        $bounds = $this->textBounds();
        if (is_string($value) && isset($bounds[$key])) {
            $value = BoundedText::cut($value, $bounds[$key]);
        }

        return parent::setAttribute($key, $value);
    }
}
