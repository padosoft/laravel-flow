<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Date;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\SystemRunLookup;
use Padosoft\LaravelFlow\Contracts\TimerRepository;
use Padosoft\LaravelFlow\Embedded\EmbeddedMode;
use Padosoft\LaravelFlow\Embedded\SystemConnection;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;
use Padosoft\LaravelFlow\Executor\Jobs\ResumeTimerJob;
use Throwable;

/**
 * Safety net for timer nodes (`NodeResult::pausedUntil()`): dispatches a resume
 * for every timer that is already due. A delayed job normally resumes each
 * timer on its own; this command covers a lost job and a queue driver that
 * cannot delay (`sync`, or a driver without delayed dispatch), and it re-drives a
 * completed timer whose run stalled because the coordinator could not be
 * enqueued. It is idempotent — resuming an already-resumed timer never re-runs
 * anything — so scheduling it every minute is safe.
 *
 * @internal
 */
final class ResumeDueTimersCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'flow:resume-due-timers
        {--limit=500 : Maximum number of due timers to resume in one run}
        {--sync : Resume in this process instead of dispatching queue jobs}';

    /**
     * @var string
     */
    protected $description = 'Resume Laravel Flow timer nodes (delay/timer) that are due.';

    public function handle(ConfigRepository $config, BusDispatcher $bus): int
    {
        if (! (bool) $config->get('laravel-flow.persistence.enabled', false)) {
            $this->error('Enable laravel-flow.persistence.enabled before resuming timers: timers are persisted node state.');

            return self::FAILURE;
        }

        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($limit === false) {
            $this->error('Set --limit to a positive integer.');

            return self::FAILURE;
        }

        $store = $this->laravel->make(FlowStore::class);
        $timers = $store->runNodes();

        if (! $timers instanceof TimerRepository) {
            $this->error('The configured run-node repository does not implement Padosoft\LaravelFlow\Contracts\TimerRepository, so timers cannot be resumed.');

            return self::FAILURE;
        }

        $storeConnection = $store instanceof LockableFlowStore ? $store->connectionName() : null;

        try {
            SystemConnection::assertSweepCanSeeTimers($storeConnection, $config);
        } catch (PersistenceUnavailableException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (EmbeddedMode::isEmbedded($config) && ! $store->runs() instanceof SystemRunLookup) {
            $this->error('Embedded timer sweep requires the run repository to implement Padosoft\LaravelFlow\Contracts\SystemRunLookup.');

            return self::FAILURE;
        }

        try {
            $due = $timers->dueTimers(Date::now(), $limit);
        } catch (Throwable) {
            $this->error('Laravel Flow could not read the due timers. Publish and run the v2.6 migrations, and check the persistence connection.');

            return self::FAILURE;
        }

        $queue = $config->get('laravel-flow.executor.queue');
        $queue = is_string($queue) && $queue !== '' ? $queue : null;

        foreach ($due as $timer) {
            // The sweeper runs outside any host context. Tenant-scoped find()
            // would match nothing (`1 = 0`), so the run is loaded through the
            // declared system lookup and the job carries context plus tenant.
            $runs = $store->runs();
            $run = $runs instanceof SystemRunLookup
                ? $runs->findForSystem($timer['run_id'])
                : $runs->find($timer['run_id']);

            if (EmbeddedMode::isEmbedded($config) && $run === null) {
                $this->error(sprintf('Embedded timer sweep could not load run [%s] through SystemRunLookup.', $timer['run_id']));

                return self::FAILURE;
            }
            $executionContext = is_array($run?->execution_context) ? $run->execution_context : [];
            $tenantKey = EmbeddedMode::tenantKey($config);
            $tenantId = $run?->getAttribute($tenantKey);

            if (is_string($tenantId) && $tenantId !== '') {
                $executionContext[$tenantKey] = $tenantId;
                $executionContext['tenant'] ??= $tenantId;
            }

            $runQueue = $run?->queue;
            $job = new ResumeTimerJob($timer['run_id'], $timer['node_id'], is_string($runQueue) && $runQueue !== '' ? $runQueue : $queue, $executionContext);

            if ((bool) $this->option('sync')) {
                $bus->dispatchSync($job);
            } else {
                $bus->dispatch($job);
            }
        }

        $this->info(sprintf('%d due timer(s) %s.', count($due), (bool) $this->option('sync') ? 'resumed' : 'dispatched'));

        return self::SUCCESS;
    }
}
