<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use InvalidArgumentException;
use Padosoft\LaravelFlow\Contracts\ApprovalGateResolver;
use Padosoft\LaravelFlow\Contracts\HostApprovalGate;

/**
 * Resolves a host gate from node config `approval_gate`, then from node
 * type, then from a default gate name.
 *
 * @api
 */
final class MapApprovalGateResolver implements ApprovalGateResolver
{
    /**
     * @param  array<string, HostApprovalGate>  $gates  gate name => implementation
     * @param  array<string, string>  $byNodeType  node type => gate name
     */
    public function __construct(
        private readonly array $gates,
        private readonly array $byNodeType = [],
        private readonly ?string $defaultGate = null,
    ) {}

    public function resolve(string $nodeType, string $nodeId, array $nodeConfig): HostApprovalGate
    {
        $name = null;

        if (isset($nodeConfig['approval_gate']) && is_string($nodeConfig['approval_gate']) && $nodeConfig['approval_gate'] !== '') {
            $name = $nodeConfig['approval_gate'];
        } elseif (isset($this->byNodeType[$nodeType])) {
            $name = $this->byNodeType[$nodeType];
        } elseif ($this->defaultGate !== null) {
            $name = $this->defaultGate;
        }

        if ($name === null || ! isset($this->gates[$name])) {
            throw new InvalidArgumentException(sprintf(
                'No host approval gate is registered for node [%s] of type [%s].',
                $nodeId,
                $nodeType,
            ));
        }

        return $this->gates[$name];
    }
}
