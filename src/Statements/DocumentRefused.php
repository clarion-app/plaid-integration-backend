<?php

namespace ClarionApp\PlaidIntegration\Statements;

use RuntimeException;

/**
 * Thrown by the sink from its header hook to stop a transfer before any body
 * byte is read. The sink's verdict says why; the exception carries no text.
 */
class DocumentRefused extends RuntimeException
{
}
