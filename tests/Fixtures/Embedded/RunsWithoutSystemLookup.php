<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Models\FlowRunRecord;

final class RunsWithoutSystemLookup implements RunRepository
{
    public function __construct(private readonly RunRepository $inner) {}

    public function create(array $attributes): FlowRunRecord
    {
        return $this->inner->create($attributes);
    }

    public function update(string $runId, array $attributes): FlowRunRecord
    {
        return $this->inner->update($runId, $attributes);
    }

    public function find(string $runId): ?FlowRunRecord
    {
        return $this->inner->find($runId);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?FlowRunRecord
    {
        return $this->inner->findByIdempotencyKey($idempotencyKey);
    }
}
