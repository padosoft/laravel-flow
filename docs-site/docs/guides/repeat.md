---
title: Repeat until
description: Run a published child flow until a condition matches, with a hard iteration cap.
---

# Repeat until

`flow.repeat` runs a published child flow once per iteration, in order, until `until` matches the child output or `maxIterations` is reached. The parent graph stays acyclic: every iteration is a child run with its own `child_index`.

Use it for publication retries, an `unknown` status that must be checked before sending again, or any poll whose length is not known when the graph is published.

```php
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
])
```

`maxIterations` is required and cannot exceed `laravel-flow.repeat.max_iterations`. Delays use the same durable timers as `pausedUntil()`: a queued run stores `resume_at`, and `flow:resume-due-timers` is the safety net. A paused child (approval, host gate, or timer) pauses the repeat node.

The node emits `result`, `iterations`, `status` (`satisfied` or `exhausted`), and optionally `history`. See [`docs/REPEAT.md`](https://github.com/padosoft/laravel-flow/blob/main/docs/REPEAT.md) for the full contract, compensation, and the publication example.
