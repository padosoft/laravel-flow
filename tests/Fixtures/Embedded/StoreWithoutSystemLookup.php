<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;

final class StoreWithoutSystemLookup implements FlowStore
{
    public function __construct(private readonly FlowStore $inner) {}

    public function runs(): RunRepository
    {
        return new RunsWithoutSystemLookup($this->inner->runs());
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
        return $this->inner->transaction($callback);
    }
}
