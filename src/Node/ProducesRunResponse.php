<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

/**
 * Marker: the `response` output of a node whose handler implements this
 * interface is the run's answer to whoever launched it (a person, a chat, an
 * agent). When several such nodes succeed, the last one in topological order
 * wins. The engine exposes it as `GraphRunResult::$response` (synchronous and
 * dry runs) and through `FlowEngine::runResponse()` (queued runs, read back
 * from the persisted node rows).
 *
 * The built-in `flow.respond` node implements it; a host may mark its own
 * handlers too. The `response` output should be a JSON-encodable array.
 *
 * @api
 */
interface ProducesRunResponse {}
