<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

/**
 * Optional second phase of a {@see DeclaresExternalEffects} handler.
 *
 * `execute()` performs the external call with no open store transaction.
 * Flow then reopens a transaction and calls `apply()` so the host write and
 * the node row commit together.
 *
 * @api
 */
interface AppliesExternalResult
{
    public function apply(NodeContext $context, NodeResult $result): NodeResult;
}
