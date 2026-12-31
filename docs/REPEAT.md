# Repeat until (`flow.repeat`)

`flow.repeat` is the 3.3 control node for a process whose step count is not known in advance: publication retries, an `unknown` status that must be checked before sending again, an approval hold, or any poll that stops when a condition becomes true.

The parent graph stays acyclic. Each iteration is a child run of a published flow, recorded in `flow_node_children` with a rising `child_index`. The unique key `(run_id, parent_node_id, child_index)` is what stops a resume or a worker retry from launching the same iteration twice.

## Configuration

| Input | Meaning |
| --- | --- |
| `flow` | Published child flow name. |
| `version` | Optional pinned child version. |
| `input` | Input of the first iteration. |
| `until` | `ConditionEvaluator` group, evaluated on the child run output. True ends the loop with `status=satisfied`. |
| `maxIterations` | Required. Also capped by `laravel-flow.repeat.max_iterations`. |
| `delaySeconds` | Fixed wait between iterations, using the existing durable timer. |
| `backoff` | `{strategy: fixed\|exponential, delaySeconds, multiplier?, maxDelaySeconds?}`. Mutually exclusive with `delaySeconds`. |
| `carry` | `original` (default), `output`, or `merge`. How the next iteration input is built. |
| `onExhausted` | `fail` (default) or `succeed` with `status=exhausted`. |
| `onChildFailure` | `fail` (default) or `iterate` (evaluate `until` on `{error, status, output}`). |
| `history` | When true, emit a compact list of iteration outcomes, capped by `historyLimit` / config. |

Outputs: `result` (last child output), `iterations`, `status` (`satisfied` or `exhausted`), optional `history`.

## Pause, delay, failure

A child that pauses (approval, host gate, or timer) pauses the repeat node. When that child later finishes, the join continues the loop.

A delay between iterations uses `resume_at` and `flow:resume-due-timers`. The worker does not `sleep`. A synchronous run may wait inline only up to `executor.max_inline_delay_seconds`; a longer wait must run queued. After the wait, `flow.repeat` re-enters instead of completing, so the next iteration can start. `resume_at` is cleared whenever the node pauses to wait for a child, so the sweeper cannot treat that pause as a due delay.

A custom run-node store that uses `flow.repeat` with `delaySeconds` or `backoff` must implement `Contracts\RepeatTimerRepository`. Without it the delay fails explicitly: the default timer resume would mark the node `succeeded` and close the loop.

Embedded mode stamps the tenant on child runs and restores it on timer jobs. The sweeper uses `embedded.system_connection` under PostgreSQL row security. No sleep and no external call run inside an open host transaction.

## Dry-run, cost, compensation, replay

A dry run skips the node and writes nothing. `DryRunPlanner` multiplies the node's `iterations` cost hint by `maxIterations`.

If a later node fails, saga compensation walks completed iterations in reverse `child_index` order and compensates each child graph that has compensatable nodes. A failed `flow.repeat` is included in that pass so exhausted loops still roll back.

`flow:replay` creates a new parent run and re-executes the loop. `flow:forensics` exports the parent node outputs, including `iterations`, `status`, and optional `history` with child run ids. Export each child run separately for the iteration body.

## Example: publish with retry and unknown-status check

The child flow publishes, then reads status. Status `unknown` is not a failure: the loop waits and tries again, up to `maxIterations`.

```php
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;

$child = new GraphDefinition([
    new GraphNode('publish', 'brand.publication.attempt'),
    new GraphNode('status', 'brand.publication.status'),
], [
    new Connection('publish', 'receipt', 'status', 'receipt'),
]);

$parent = new GraphDefinition([
    new GraphNode('repeat', 'flow.repeat', [
        'flow' => 'brand.publication.attempt',
        'input' => ['brand_id' => 'b-1'],
        'until' => [
            'op' => 'and',
            'items' => [
                ['field' => 'status.state', 'operator' => 'eq', 'value' => 'published'],
            ],
        ],
        'maxIterations' => 8,
        'backoff' => [
            'strategy' => 'exponential',
            'delaySeconds' => 5,
            'multiplier' => 2,
            'maxDelaySeconds' => 60,
        ],
        'carry' => 'merge',
        'onExhausted' => 'fail',
        'onChildFailure' => 'iterate',
        'history' => true,
    ]),
], []);
```

Publish `brand.publication.attempt` before publishing the parent. Run the parent queued when the backoff can exceed the inline delay cap.
