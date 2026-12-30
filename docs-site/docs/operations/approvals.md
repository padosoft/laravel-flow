---
title: Approvals
description: Approval gate operations.
---

# Approvals

In embedded mode `flow.approval` calls the host gate and pauses on the returned id. The host writes the decision and resumes with `Flow::resumeFromHostGate()`. Different nodes may resolve different gates. See [Embedded mode](/guides/embedded-mode).

An approval gate pauses a persisted run, emits and persists `FlowPaused`, and issues a pending approval record when persistence is enabled.

```php
Flow::define('invoice.pay')
    ->withInput(['invoice_id'])
    ->step('validate', ValidateInvoice::class)
    ->approvalGate('finance_approval')
    ->step('pay', PayInvoice::class)
        ->compensateWith(ReverseInvoicePayment::class)
    ->register();
```

::: tabs
### Resume

```php
$run = Flow::resume($token, ['approved_reason' => 'Budget owner approved'], $actor);
```

### Reject

```php
$run = Flow::reject($token, ['reason' => 'Budget exceeded'], $actor);
```
:::

## CLI decisions

Use `flow:approve` and `flow:reject` for operator decisions from the console or automation.
