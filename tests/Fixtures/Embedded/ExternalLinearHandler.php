<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\FlowContext;
use Padosoft\LaravelFlow\FlowStepHandler;
use Padosoft\LaravelFlow\FlowStepResult;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;

final class ExternalLinearHandler implements DeclaresExternalEffects, FlowStepHandler
{
    public static bool $sawOpenTransaction = false;

    public function execute(FlowContext $context): FlowStepResult
    {
        self::$sawOpenTransaction = DB::connection()->transactionLevel() > 0;

        return FlowStepResult::success(['called' => true]);
    }
}
