<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Contracts\HostApprovalGate;

final class RecordingHostGate implements HostApprovalGate
{
    /** @var list<array{run: string, node: string, gate: string}> */
    public static array $requests = [];

    public function __construct(
        private readonly string $name,
    ) {}

    public function request(string $runId, string $nodeId, array $request): string
    {
        $id = $this->name.':'.$runId.':'.$nodeId;
        self::$requests[] = ['run' => $runId, 'node' => $nodeId, 'gate' => $this->name];

        return $id;
    }
}
