<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;

/**
 * A node handler that performs work which must not run inside a database
 * transaction: network I/O, a model/AI call, a third-party API.
 *
 * In embedded mode the executor uses the close / call / reopen pattern:
 * it commits (or leaves) the current unit of work, runs the handler, then
 * opens a new {@see FlowStore::transaction()}
 * and writes the node row together with whatever the handler applied.
 *
 * A handler that only writes the host database MUST NOT implement this
 * interface: those writes and the node row share one commit.
 *
 * The host's {@see ExecutionContextResolver::restore()}
 * must not hold a transaction across the whole job. Tenant context that
 * depends on `SET LOCAL` belongs inside each store transaction, not around
 * the external call.
 *
 * @api
 */
interface DeclaresExternalEffects {}
