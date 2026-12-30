<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Contract;

use Padosoft\LaravelFlow\Contracts\ApprovalGateResolver;
use Padosoft\LaravelFlow\Contracts\HostApprovalGate;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\ManagesNodeTransactions;
use Padosoft\LaravelFlow\Contracts\OutboxRepository;
use Padosoft\LaravelFlow\Contracts\SystemRunLookup;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Node\AppliesExternalResult;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Pins the additive 3.2 embedded-mode surface.
 */
final class V32ApiContractTest extends TestCase
{
    public function test_embedded_contracts_are_api(): void
    {
        foreach ([
            LockableFlowStore::class,
            OutboxRepository::class,
            HostApprovalGate::class,
            ApprovalGateResolver::class,
            TenantStamp::class,
            DeclaresExternalEffects::class,
            AppliesExternalResult::class,
            SystemRunLookup::class,
            ManagesNodeTransactions::class,
        ] as $type) {
            $reflection = new ReflectionClass($type);
            $this->assertTrue($reflection->isInterface());
            $this->assertStringContainsString('@api', (string) $reflection->getDocComment());
        }
    }

    public function test_resume_from_host_gate_is_public(): void
    {
        $this->assertTrue((new ReflectionClass(FlowEngine::class))->hasMethod('resumeFromHostGate'));
    }
}
