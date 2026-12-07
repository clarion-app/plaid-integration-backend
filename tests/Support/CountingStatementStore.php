<?php

namespace Tests\Support;

use ClarionApp\PlaidIntegration\Statements\DocumentCipher;
use ClarionApp\PlaidIntegration\Statements\StatementSink;
use ClarionApp\PlaidIntegration\Statements\StatementStore;

/**
 * The real store whose sinks also count the bytes the transfer hands them, so
 * a test can see how much of a body was received before a refusal stopped it.
 * Everything else is the production code: each sink runs its own write().
 */
final class CountingStatementStore extends StatementStore
{
    /** @return list<int> the bytes offered to each sink */
    public function received(): array
    {
        return array_map(fn (\stdClass $c) => $c->bytes, $this->counters);
    }

    /** @var list<\stdClass> one counter (`bytes`) per sink, in the order the sinks were made */
    public array $counters = [];

    public function __construct(DocumentCipher $cipher)
    {
        parent::__construct($cipher);
        $this->cipherForSinks = $cipher;
    }

    private DocumentCipher $cipherForSinks;

    public function sink(string $attemptId, string $statementId): StatementSink
    {
        $counter = new \stdClass();
        $counter->bytes = 0;
        $this->counters[] = $counter;

        return new class($this, $this->cipherForSinks, $attemptId, $statementId, $counter) extends StatementSink {
            public function __construct(StatementStore $store, DocumentCipher $cipher, string $attemptId, string $statementId, private \stdClass $counter)
            {
                parent::__construct($store, $cipher, $attemptId, $statementId);
            }

            public function write(string $string): int
            {
                $this->counter->bytes += strlen($string);

                return parent::write($string);
            }
        };
    }
}
