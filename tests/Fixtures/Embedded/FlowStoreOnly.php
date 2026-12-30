<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;

/**
 * FlowStore without ManagesNodeTransactions, used to exercise the fallback.
 */
final class FlowStoreOnly implements FlowStore
{
    public int $transactions = 0;

    public function __construct(private readonly FlowStore $inner) {}

    public function runs(): RunRepository
    {
        return $this->inner->runs();
    }

    public function runNodes(): RunNodeRepository
    {
        return $this->inner->runNodes();
    }

    public function audit(): AuditRepository
    {
        return $this->inner->audit();
    }

    public function transaction(callable $callback): mixed
    {
        $this->transactions++;

        return $this->inner->transaction($callback);
    }
}
