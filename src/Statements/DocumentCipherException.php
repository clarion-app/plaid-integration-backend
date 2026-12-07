<?php

namespace ClarionApp\PlaidIntegration\Statements;

use RuntimeException;

/** A stored document that cannot be read: wrong key, wrong statement, damaged, cut short or in the wrong order. */
class DocumentCipherException extends RuntimeException
{
}
