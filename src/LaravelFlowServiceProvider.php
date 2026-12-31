<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow;

use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Concurrency\Driver as ConcurrencyDriver;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Approval\AllowTokenHolderApproverResolver;
use Padosoft\LaravelFlow\Broadcasting\GraphProgressBroadcaster;
use Padosoft\LaravelFlow\Conditions\InputPathFieldResolver;
use Padosoft\LaravelFlow\Console\ApproveFlowCommand;
use Padosoft\LaravelFlow\Console\DeliverWebhookOutboxCommand;
use Padosoft\LaravelFlow\Console\ExportFlowDefinitionCommand;
use Padosoft\LaravelFlow\Console\ForensicsCommand;
use Padosoft\LaravelFlow\Console\ImportFlowDefinitionCommand;
use Padosoft\LaravelFlow\Console\NodeCatalogCommand;
use Padosoft\LaravelFlow\Console\PruneFlowRunsCommand;
use Padosoft\LaravelFlow\Console\RejectFlowCommand;
use Padosoft\LaravelFlow\Console\ReplayFlowRunCommand;
use Padosoft\LaravelFlow\Console\ResumeDueTimersCommand;
use Padosoft\LaravelFlow\Console\TaintCommand;
use Padosoft\LaravelFlow\Context\NullContextResolver;
use Padosoft\LaravelFlow\Contracts\ApprovalGateResolver;
use Padosoft\LaravelFlow\Contracts\ApprovalRepository;
use Padosoft\LaravelFlow\Contracts\ApproverResolver;
use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\NodeCacheRepository;
use Padosoft\LaravelFlow\Contracts\NodeChildRepository;
use Padosoft\LaravelFlow\Contracts\OutboxRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Dashboard\Authorization\DashboardActionAuthorizer;
use Padosoft\LaravelFlow\Dashboard\Authorization\DenyAllAuthorizer;
use Padosoft\LaravelFlow\Dashboard\FlowDashboardReadModel;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Embedded\EmbeddedMode;
use Padosoft\LaravelFlow\Embedded\HostDelegatingApprovalRepository;
use Padosoft\LaravelFlow\Embedded\MapApprovalGateResolver;
use Padosoft\LaravelFlow\Embedded\NullTenantStamp;
use Padosoft\LaravelFlow\Embedded\TenantColumnGuard;
use Padosoft\LaravelFlow\Exceptions\FlowInputException;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;
use Padosoft\LaravelFlow\Executor\Attributes\Retry;
use Padosoft\LaravelFlow\Executor\ChildFlowRunner;
use Padosoft\LaravelFlow\Executor\GraphApprovalCoordinator;
use Padosoft\LaravelFlow\Executor\GraphEvents;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\GraphSaga;
use Padosoft\LaravelFlow\Executor\InputRouter;
use Padosoft\LaravelFlow\Executor\JoinCoordinator;
use Padosoft\LaravelFlow\Executor\NodeCache;
use Padosoft\LaravelFlow\Executor\NodeExecutor;
use Padosoft\LaravelFlow\Executor\NodeResolver;
use Padosoft\LaravelFlow\Executor\Nodes\ApprovalGateNode;
use Padosoft\LaravelFlow\Executor\Nodes\ConditionsNode;
use Padosoft\LaravelFlow\Executor\Nodes\ForEachNode;
use Padosoft\LaravelFlow\Executor\Nodes\MapNode;
use Padosoft\LaravelFlow\Executor\Nodes\MergeNode;
use Padosoft\LaravelFlow\Executor\Nodes\RepeatNode;
use Padosoft\LaravelFlow\Executor\Nodes\RespondNode;
use Padosoft\LaravelFlow\Executor\Nodes\SubFlowNode;
use Padosoft\LaravelFlow\Executor\QueueGraphCoordinator;
use Padosoft\LaravelFlow\Executor\ReadinessResolver;
use Padosoft\LaravelFlow\Executor\Repeat\RepeatCoordinator;
use Padosoft\LaravelFlow\Executor\TimerResumer;
use Padosoft\LaravelFlow\Forensics\ForensicExporter;
use Padosoft\LaravelFlow\Forensics\ForensicVerifier;
use Padosoft\LaravelFlow\Graph\DefinitionSigner;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionNotFoundException;
use Padosoft\LaravelFlow\Graph\GraphValidator;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\NodeCatalog;
use Padosoft\LaravelFlow\Node\NodeDefinitionFactory;
use Padosoft\LaravelFlow\Node\NodeDiscovery;
use Padosoft\LaravelFlow\Node\NodeRegistry;
use Padosoft\LaravelFlow\Persistence\EloquentApprovalRepository;
use Padosoft\LaravelFlow\Persistence\EloquentDefinitionRepository;
use Padosoft\LaravelFlow\Persistence\EloquentFlowStore;
use Padosoft\LaravelFlow\Persistence\EloquentNodeCacheRepository;
use Padosoft\LaravelFlow\Persistence\EloquentNodeChildRepository;
use Padosoft\LaravelFlow\Persistence\EloquentWebhookOutboxRepository;
use Padosoft\LaravelFlow\Persistence\ErrorMessageRedactor;
use Padosoft\LaravelFlow\Persistence\ExecutionScopedPayloadRedactor;
use Padosoft\LaravelFlow\Persistence\KeyBasedPayloadRedactor;
use Padosoft\LaravelFlow\Provenance\TaintAnalyzer;
use Throwable;

/**
 * Service provider for padosoft/laravel-flow.
 *
 * Registers {@see FlowEngine} as a container singleton and exposes the
 * opt-in persistence repositories used by v0.2.
 *
 * @internal The service provider class is wired by Laravel package auto-
 * discovery and is not part of the v1.0 SemVer-covered surface. Host
 * applications must not extend this class; bind your own contracts on
 * top of {@see Contracts} interfaces instead.
 */
final class LaravelFlowServiceProvider extends ServiceProvider
{
    /**
     * Executor node types shipped by the package and always registered.
     *
     * @var list<class-string>
     */
    private const BUILTIN_NODE_HANDLERS = [
        MergeNode::class,
        SubFlowNode::class,
        ForEachNode::class,
        MapNode::class,
        RepeatNode::class,
        ApprovalGateNode::class,
        ConditionsNode::class,
        RespondNode::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/laravel-flow.php',
            'laravel-flow',
        );

        $this->app->singleton(FlowEngine::class, function (Container $app): FlowEngine {
            /** @var array<string, mixed> $config */
            $config = $app->make(ConfigRepository::class)->get('laravel-flow', []);
            /** @var Dispatcher $events */
            $events = $app->make(Dispatcher::class);

            return new FlowEngine(
                $app,
                $events,
                $config,
                clock: static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                compensationConcurrencyDriver: $this->compensationConcurrencyDriver($app, $config),
            );
        });

        $this->app->singleton(PayloadRedactor::class, function (Container $app): PayloadRedactor {
            /** @var array<string, mixed> $redaction */
            $redaction = $app->make(ConfigRepository::class)->get('laravel-flow.persistence.redaction', []);

            return new KeyBasedPayloadRedactor(
                enabled: (bool) ($redaction['enabled'] ?? true),
                keys: array_values(array_filter((array) ($redaction['keys'] ?? []), 'is_string')),
                replacement: (string) ($redaction['replacement'] ?? '[redacted]'),
            );
        });

        // Forensics: the exporter re-applies the bound redactor because an
        // EXPORT leaves the system — the bar for a document that travels is not
        // the bar for a row in your own database. The verifier needs the node
        // registry to know each node's port contract before it can re-derive an
        // input map.
        $this->app->bind(ForensicExporter::class, fn (Container $app): ForensicExporter => new ForensicExporter(
            $app->make(PayloadRedactor::class),
        ));

        $this->app->bind(ForensicVerifier::class, fn (Container $app): ForensicVerifier => new ForensicVerifier(
            $app->make(NodeRegistry::class),
        ));

        $this->app->singleton(ExecutionScopedPayloadRedactor::class, fn (Container $app): ExecutionScopedPayloadRedactor => new ExecutionScopedPayloadRedactor($app));

        $this->app->singleton(FlowStore::class, function (Container $app): FlowStore {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            $systemConnection = $app->make(ConfigRepository::class)->get('laravel-flow.embedded.system_connection');

            return new EloquentFlowStore(
                connection: $connection,
                redactor: $app->make(ExecutionScopedPayloadRedactor::class),
                reentrant: EmbeddedMode::isEmbedded($app->make(ConfigRepository::class)),
                tenant: $app->make(TenantStamp::class),
                systemConnection: is_string($systemConnection) && $systemConnection !== '' ? $systemConnection : null,
            );
        });

        $this->app->bind(RunRepository::class, fn (Container $app): RunRepository => $app->make(FlowStore::class)->runs());
        $this->app->bind(RunNodeRepository::class, fn (Container $app): RunNodeRepository => $app->make(FlowStore::class)->runNodes());
        $this->app->bind(NodeChildRepository::class, function (Container $app): NodeChildRepository {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            return new EloquentNodeChildRepository($connection, $app->make(ExecutionScopedPayloadRedactor::class));
        });
        $this->app->bind(NodeCacheRepository::class, function (Container $app): NodeCacheRepository {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            return new EloquentNodeCacheRepository($connection);
        });
        $this->app->bind(AuditRepository::class, fn (Container $app): AuditRepository => $app->make(FlowStore::class)->audit());
        $this->app->singleton(EloquentWebhookOutboxRepository::class, function (Container $app): EloquentWebhookOutboxRepository {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');
            $embedded = EmbeddedMode::isEmbedded($app->make(ConfigRepository::class));

            return new EloquentWebhookOutboxRepository(
                connection: $connection,
                redactor: $app->make(ExecutionScopedPayloadRedactor::class),
                tenant: $app->make(TenantStamp::class),
                embedded: $embedded,
            );
        });
        $this->app->singleton(OutboxRepository::class, fn (Container $app): OutboxRepository => $app->make(EloquentWebhookOutboxRepository::class));
        $this->app->singleton(WebhookDeliveryClient::class, function (Container $app): WebhookDeliveryClient {
            /** @var mixed $secret */
            $secret = $app->make(ConfigRepository::class)->get('laravel-flow.webhook.secret');
            /** @var mixed $timeoutSeconds */
            $timeoutSeconds = $app->make(ConfigRepository::class)->get('laravel-flow.webhook.timeout_seconds', 5);

            return new WebhookDeliveryClient(
                timeoutSeconds: is_numeric($timeoutSeconds) && (int) $timeoutSeconds >= 1 ? (int) $timeoutSeconds : 5,
                secret: is_string($secret) && $secret !== '' ? $secret : null,
            );
        });
        $this->app->bind(ApprovalRepository::class, function (Container $app): ApprovalRepository {
            if (EmbeddedMode::isEmbedded($app->make(ConfigRepository::class))) {
                return new HostDelegatingApprovalRepository;
            }

            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            return new EloquentApprovalRepository(
                connection: $connection,
                redactor: $app->make(ExecutionScopedPayloadRedactor::class),
            );
        });
        $this->app->singleton(TenantStamp::class, function (Container $app): TenantStamp {
            if (! EmbeddedMode::isEmbedded($app->make(ConfigRepository::class))) {
                return new NullTenantStamp;
            }

            return new ArrayTenantStamp(EmbeddedMode::tenantKey($app->make(ConfigRepository::class)));
        });
        $this->app->bind(ApprovalGateResolver::class, function (Container $app): ApprovalGateResolver {
            $configured = $app->make(ConfigRepository::class)->get('laravel-flow.approval.gate_resolver');

            if (is_string($configured) && $configured !== '') {
                $resolver = $app->make($configured);

                if (! $resolver instanceof ApprovalGateResolver) {
                    throw new InvalidArgumentException(sprintf(
                        'laravel-flow.approval.gate_resolver [%s] must implement %s.',
                        $configured,
                        ApprovalGateResolver::class,
                    ));
                }

                return $resolver;
            }

            return new MapApprovalGateResolver([]);
        });
        $this->app->singleton(ApprovalTokenManager::class, function (Container $app): ApprovalTokenManager {
            /** @var mixed $ttlMinutes */
            $ttlMinutes = $app->make(ConfigRepository::class)->get('laravel-flow.approval.token_ttl_minutes', 1440);

            return new ApprovalTokenManager(
                approvals: $app->make(ApprovalRepository::class),
                tokenTtlMinutes: is_numeric($ttlMinutes) && (int) $ttlMinutes >= 1 ? (int) $ttlMinutes : 1440,
                clock: static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                events: new GraphEvents($app),
            );
        });
        $this->app->singleton(FlowDashboardReadModel::class, function (Container $app): FlowDashboardReadModel {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            return new FlowDashboardReadModel(connection: $connection);
        });
        $this->app->bind(DashboardActionAuthorizer::class, DenyAllAuthorizer::class);
        $this->app->bind(DefinitionSigner::class, function (Container $app): DefinitionSigner {
            /** @var mixed $secret */
            $secret = $app->make(ConfigRepository::class)->get('laravel-flow.definitions.signing_secret');

            return new DefinitionSigner(
                secret: is_string($secret) && $secret !== '' ? $secret : null,
            );
        });
        $this->app->bind(DefinitionRepository::class, function (Container $app): DefinitionRepository {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');

            return new EloquentDefinitionRepository(
                connection: $connection,
                validator: $app->make(GraphValidator::class),
                signer: $app->make(DefinitionSigner::class),
            );
        });

        $this->app->singleton(NodeDefinitionFactory::class);
        $this->app->singleton(NodeRegistry::class, function (Container $app): NodeRegistry {
            $registry = new NodeRegistry($app->make(NodeDefinitionFactory::class));
            // Package built-in executor node types are always present, before
            // host config/discovery, so control primitives like flow.merge
            // cannot be accidentally dropped by an app's node configuration.
            $registry->registerMany(self::BUILTIN_NODE_HANDLERS);
            /** @var mixed $configured */
            $configured = $app->make(ConfigRepository::class)->get('laravel-flow.nodes.handlers', []);
            /** @var list<class-string> $handlers */
            $handlers = array_values(array_filter(
                is_array($configured) ? $configured : [],
                static fn (mixed $handler): bool => is_string($handler),
            ));
            $registry->registerMany($handlers);
            $this->discoverNodes($registry, $app);

            return $registry;
        });
        $this->app->singleton(NodeCatalog::class);

        // Stateless and derived entirely from the node catalog, so one
        // instance serves the validator, the console command and any host
        // that wants to ask the question itself.
        $this->app->singleton(TaintAnalyzer::class);
        $this->app->singleton(GraphValidator::class, function (Container $app): GraphValidator {
            return new GraphValidator(
                $app->make(NodeRegistry::class),
                $app->make(TaintAnalyzer::class),
                static function (string $flow, ?int $version) use ($app): bool {
                    $definitions = $app->make(DefinitionRepository::class);

                    try {
                        $stored = $version !== null
                            ? $definitions->find($flow, $version)
                            : $definitions->latest($flow, 'published');
                    } catch (DefinitionNotFoundException) {
                        return false;
                    }

                    return $stored !== null && $stored->status === 'published';
                },
            );
        });

        $this->app->singleton(ReadinessResolver::class);
        $this->app->singleton(InputRouter::class);
        $this->app->singleton(NodeResolver::class, fn (Container $app): NodeResolver => new NodeResolver($app->make(NodeRegistry::class), $app));
        $this->app->bind(NodeCache::class, fn (Container $app): NodeCache => new NodeCache(
            $app->make(NodeCacheRepository::class),
            $app->make(ExecutionScopedPayloadRedactor::class),
            static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
        ));
        $this->app->singleton(GraphProgressBroadcaster::class, function (Container $app): GraphProgressBroadcaster {
            /** @var array<string, mixed> $broadcasting */
            $broadcasting = $app->make(ConfigRepository::class)->get('laravel-flow.broadcasting', []);
            $prefix = $broadcasting['channel_prefix'] ?? 'laravel-flow';

            return new GraphProgressBroadcaster(
                $app->make(Dispatcher::class),
                (bool) ($broadcasting['enabled'] ?? false),
                is_string($prefix) && $prefix !== '' ? $prefix : 'laravel-flow',
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
            );
        });
        $this->app->singleton(NodeExecutor::class, function (Container $app): NodeExecutor {
            /** @var array<string, mixed> $persistence */
            $persistence = $app->make(ConfigRepository::class)->get('laravel-flow.persistence', []);
            $persistenceEnabled = (bool) ($persistence['enabled'] ?? false);
            $cache = $persistenceEnabled ? $app->make(NodeCache::class) : null;
            $approvalTokens = $persistenceEnabled ? $app->make(ApprovalTokenManager::class) : null;

            // Same gate as $cache/$approvalTokens: with persistence off, persist()
            // writes nothing (dry-run parity), so there is no error_message write
            // to protect. When on, redact exactly like v1's safeErrorMessage().
            $errorMessageRedactor = null;
            $payloadRedactor = null;

            if ($persistenceEnabled) {
                /** @var array<string, mixed> $redaction */
                $redaction = is_array($persistence['redaction'] ?? null) ? $persistence['redaction'] : [];
                $errorMessageRedactor = new ErrorMessageRedactor($redaction);
                $payloadRedactor = $app->make(ExecutionScopedPayloadRedactor::class);
            }

            return new NodeExecutor(
                $app->make(NodeResolver::class),
                $app->make(InputRouter::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                $cache,
                $approvalTokens,
                $errorMessageRedactor,
                $payloadRedactor,
                $this->executorDefaultRetry($app),
                $app->make(GraphProgressBroadcaster::class),
                max(0, (int) $app->make(ConfigRepository::class)->get('laravel-flow.executor.max_inline_delay_seconds', 5)),
                (bool) $app->make(ConfigRepository::class)->get('laravel-flow.executor.preemptive_timeout', true),
                new GraphEvents($app),
                $app->make(ApproverResolver::class),
            );
        });
        $this->app->bind(GraphSaga::class, function (Container $app): GraphSaga {
            /** @var array<string, mixed> $config */
            $config = $app->make(ConfigRepository::class)->get('laravel-flow', []);

            return new GraphSaga(
                $app->make(NodeResolver::class),
                $app,
                $this->compensationConcurrencyDriver($app, $config),
            );
        });
        $this->app->bind(ConditionFieldResolver::class, function (Container $app): ConditionFieldResolver {
            $class = $app->make(ConfigRepository::class)->get('laravel-flow.conditions.field_resolver');

            if (! is_string($class) || $class === '') {
                $class = InputPathFieldResolver::class;
            }

            $resolver = $app->make($class);

            if (! $resolver instanceof ConditionFieldResolver) {
                throw new InvalidArgumentException(sprintf(
                    'laravel-flow.conditions.field_resolver [%s] must implement %s.',
                    $class,
                    ConditionFieldResolver::class,
                ));
            }

            return $resolver;
        });
        $this->app->bind(ApproverResolver::class, function (Container $app): ApproverResolver {
            $class = $app->make(ConfigRepository::class)->get('laravel-flow.approval.approver_resolver');

            if (! is_string($class) || $class === '') {
                $class = AllowTokenHolderApproverResolver::class;
            }

            $resolver = $app->make($class);

            if (! $resolver instanceof ApproverResolver) {
                throw new InvalidArgumentException(sprintf(
                    'laravel-flow.approval.approver_resolver [%s] must implement %s.',
                    $class,
                    ApproverResolver::class,
                ));
            }

            return $resolver;
        });
        $this->app->bind(ExecutionContextResolver::class, function (Container $app): ExecutionContextResolver {
            $class = $app->make(ConfigRepository::class)->get('laravel-flow.context_resolver');

            if (! is_string($class) || $class === '') {
                $class = NullContextResolver::class;
            }

            $resolver = $app->make($class);

            if (! $resolver instanceof ExecutionContextResolver) {
                throw new InvalidArgumentException(sprintf(
                    'laravel-flow.context_resolver [%s] must implement %s.',
                    $class,
                    ExecutionContextResolver::class,
                ));
            }

            return $resolver;
        });
        $this->app->bind(GraphRunner::class, function (Container $app): GraphRunner {
            /** @var array<string, mixed> $persistence */
            $persistence = $app->make(ConfigRepository::class)->get('laravel-flow.persistence', []);
            $store = (bool) ($persistence['enabled'] ?? false) ? $app->make(FlowStore::class) : null;

            return new GraphRunner(
                $app->make(NodeExecutor::class),
                $app->make(ReadinessResolver::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                $store,
                $app->make(GraphSaga::class),
                $this->graphCompensationStrategy($app),
                $app->make(GraphProgressBroadcaster::class),
                new GraphEvents($app),
                $app->make(NodeRegistry::class),
            );
        });
        $this->app->bind(ChildFlowRunner::class, fn (Container $app): ChildFlowRunner => new ChildFlowRunner(
            $app->make(DefinitionRepository::class),
            $app->make(FlowEngine::class),
            $app->make(NodeChildRepository::class),
            $app->make(FlowStore::class),
            static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
        ));
        $this->app->bind(RepeatCoordinator::class, function (Container $app): RepeatCoordinator {
            $queue = $app->make(ConfigRepository::class)->get('laravel-flow.executor.queue');

            return new RepeatCoordinator(
                $app->make(ChildFlowRunner::class),
                $app->make(NodeChildRepository::class),
                $app->make(FlowStore::class),
                $app->make(GraphSaga::class),
                $app->make(ConfigRepository::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                $app->make(BusDispatcher::class),
                is_string($queue) && $queue !== '' ? $queue : null,
            );
        });
        $this->app->bind(JoinCoordinator::class, function (Container $app): JoinCoordinator {
            $lockStore = $app->make(ConfigRepository::class)->get('laravel-flow.executor.lock_store')
                ?? $app->make(ConfigRepository::class)->get('laravel-flow.queue.lock_store');

            // The join uses its own small dedicated lock TTL + bounded block wait
            // (its critical section is fast), NOT the long node-execution lock
            // config — so only the lock STORE is wired here.
            return new JoinCoordinator(
                $app->make(NodeChildRepository::class),
                $app->make(RunNodeRepository::class),
                $app->make(ChildFlowRunner::class),
                $app->make(CacheFactory::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                is_string($lockStore) && $lockStore !== '' ? $lockStore : null,
                30,
                5,
                $app->make(RepeatCoordinator::class),
            );
        });
        $this->app->bind(QueueGraphCoordinator::class, function (Container $app): QueueGraphCoordinator {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');
            $config = $app->make(ConfigRepository::class);

            $lockStore = $config->get('laravel-flow.executor.lock_store') ?? $config->get('laravel-flow.queue.lock_store');
            $lockSeconds = $config->get('laravel-flow.executor.lock_seconds') ?? $config->get('laravel-flow.queue.lock_seconds');
            $lockRetrySeconds = $config->get('laravel-flow.executor.lock_retry_seconds') ?? $config->get('laravel-flow.queue.lock_retry_seconds');
            $queue = $config->get('laravel-flow.executor.queue');

            return new QueueGraphCoordinator(
                $app->make(ConnectionResolverInterface::class),
                $app->make(FlowStore::class),
                $app->make(ReadinessResolver::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                is_string($connection) ? $connection : null,
                $app->make(JoinCoordinator::class),
                $app->make(BusDispatcher::class),
                is_string($queue) && $queue !== '' ? $queue : null,
                is_string($lockStore) && $lockStore !== '' ? $lockStore : null,
                is_numeric($lockSeconds) && (int) $lockSeconds >= 1 ? (int) $lockSeconds : 3600,
                is_numeric($lockRetrySeconds) && (int) $lockRetrySeconds >= 1 ? (int) $lockRetrySeconds : 30,
                $app->make(GraphSaga::class),
                $this->graphCompensationStrategy($app),
                $app->make(GraphProgressBroadcaster::class),
                new GraphEvents($app),
            );
        });
        $this->app->bind(TimerResumer::class, function (Container $app): TimerResumer {
            /** @var string|null $connection */
            $connection = $app->make(ConfigRepository::class)->get('laravel-flow.default_storage');
            $config = $app->make(ConfigRepository::class);

            $lockStore = $config->get('laravel-flow.executor.lock_store') ?? $config->get('laravel-flow.queue.lock_store');
            $lockSeconds = $config->get('laravel-flow.executor.lock_seconds') ?? $config->get('laravel-flow.queue.lock_seconds');
            $lockRetrySeconds = $config->get('laravel-flow.executor.lock_retry_seconds') ?? $config->get('laravel-flow.queue.lock_retry_seconds');
            $queue = $config->get('laravel-flow.executor.queue');

            return new TimerResumer(
                $app->make(ConnectionResolverInterface::class),
                $app->make(FlowStore::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                $app->make(BusDispatcher::class),
                is_string($connection) ? $connection : null,
                is_string($queue) && $queue !== '' ? $queue : null,
                is_string($lockStore) && $lockStore !== '' ? $lockStore : null,
                is_numeric($lockSeconds) && (int) $lockSeconds >= 1 ? (int) $lockSeconds : 3600,
                is_numeric($lockRetrySeconds) && (int) $lockRetrySeconds >= 1 ? (int) $lockRetrySeconds : 30,
                $app->make(GraphProgressBroadcaster::class),
            );
        });
        $this->app->bind(GraphApprovalCoordinator::class, function (Container $app): GraphApprovalCoordinator {
            $config = $app->make(ConfigRepository::class);

            $lockStore = $config->get('laravel-flow.executor.lock_store') ?? $config->get('laravel-flow.queue.lock_store');
            $lockSeconds = $config->get('laravel-flow.executor.lock_seconds') ?? $config->get('laravel-flow.queue.lock_seconds');
            $lockRetrySeconds = $config->get('laravel-flow.executor.lock_retry_seconds') ?? $config->get('laravel-flow.queue.lock_retry_seconds');
            $queue = $config->get('laravel-flow.executor.queue');

            return new GraphApprovalCoordinator(
                $app->make(FlowStore::class),
                static fn (): \DateTimeImmutable => Date::now()->toDateTimeImmutable(),
                $app->make(BusDispatcher::class),
                is_string($queue) && $queue !== '' ? $queue : null,
                is_string($lockStore) && $lockStore !== '' ? $lockStore : null,
                is_numeric($lockSeconds) && (int) $lockSeconds >= 1 ? (int) $lockSeconds : 3600,
                is_numeric($lockRetrySeconds) && (int) $lockRetrySeconds >= 1 ? (int) $lockRetrySeconds : 30,
            );
        });
    }

    /**
     * The graph saga reuses v1's `compensation_strategy` config key so both
     * engines follow one deployment-wide compensation policy. A non-string or
     * blank value falls back to reverse-order; an unsupported literal FAILS
     * FAST here (at container resolution, mirroring v1's early rejection) so a
     * bad deploy surfaces on the first graph run rather than mid-failure —
     * after nodes already ran and exactly when rollback was needed.
     */
    private function graphCompensationStrategy(Container $app): string
    {
        $strategy = $app->make(ConfigRepository::class)->get('laravel-flow.compensation_strategy');

        if (! is_string($strategy) || trim($strategy) === '') {
            return GraphSaga::STRATEGY_REVERSE_ORDER;
        }

        $strategy = trim($strategy);

        if (! in_array($strategy, [GraphSaga::STRATEGY_REVERSE_ORDER, GraphSaga::STRATEGY_PARALLEL], true)) {
            throw new FlowInputException(sprintf(
                'Unsupported compensation strategy [%s]. Supported strategies: %s, %s.',
                $strategy,
                GraphSaga::STRATEGY_REVERSE_ORDER,
                GraphSaga::STRATEGY_PARALLEL,
            ));
        }

        return $strategy;
    }

    /**
     * The fallback #[Retry] a graph node with no attribute of its own gets,
     * built from laravel-flow.executor.default_tries/default_backoff_seconds/
     * node_timeout_seconds — so a deployment can protect every node by config
     * alone without every handler repeating #[Retry]. A node's own
     * config['retry'] still overrides whichever base applies.
     */
    private function executorDefaultRetry(Container $app): Retry
    {
        /** @var array<string, mixed> $executor */
        $executor = $app->make(ConfigRepository::class)->get('laravel-flow.executor', []);

        $tries = $executor['default_tries'] ?? 1;
        $backoff = $executor['default_backoff_seconds'] ?? 0;
        $timeout = $executor['node_timeout_seconds'] ?? 0;

        return new Retry(
            tries: is_int($tries) ? $tries : 1,
            backoff: is_int($backoff) ? $backoff : 0,
            timeout: is_int($timeout) ? $timeout : 0,
        );
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/laravel-flow.php' => $this->configPath('laravel-flow.php'),
        ], 'laravel-flow-config');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations/2026_05_02_000001_create_laravel_flow_tables.php' => $this->app->databasePath('migrations/2026_05_02_000001_create_laravel_flow_tables.php'),
            __DIR__.'/../database/migrations/2026_05_04_000002_add_replay_lineage_to_laravel_flow_runs.php' => $this->app->databasePath('migrations/2026_05_04_000002_add_replay_lineage_to_laravel_flow_runs.php'),
            __DIR__.'/../database/migrations/2026_05_04_000003_create_laravel_flow_approval_and_webhook_tables.php' => $this->app->databasePath('migrations/2026_05_04_000003_create_laravel_flow_approval_and_webhook_tables.php'),
            __DIR__.'/../database/migrations/2026_05_04_000004_add_previous_token_hash_to_flow_approvals.php' => $this->app->databasePath('migrations/2026_05_04_000004_add_previous_token_hash_to_flow_approvals.php'),
            __DIR__.'/../database/migrations/2026_07_08_000005_create_flow_definitions_table.php' => $this->app->databasePath('migrations/2026_07_08_000005_create_flow_definitions_table.php'),
            __DIR__.'/../database/migrations/2026_07_08_000006_add_definition_version_to_laravel_flow_runs.php' => $this->app->databasePath('migrations/2026_07_08_000006_add_definition_version_to_laravel_flow_runs.php'),
            __DIR__.'/../database/migrations/2026_07_09_000007_create_flow_run_nodes_table.php' => $this->app->databasePath('migrations/2026_07_09_000007_create_flow_run_nodes_table.php'),
            __DIR__.'/../database/migrations/2026_07_09_000008_add_graph_columns_to_laravel_flow_runs.php' => $this->app->databasePath('migrations/2026_07_09_000008_add_graph_columns_to_laravel_flow_runs.php'),
            __DIR__.'/../database/migrations/2026_07_09_000009_migrate_flow_steps_to_run_nodes.php' => $this->app->databasePath('migrations/2026_07_09_000009_migrate_flow_steps_to_run_nodes.php'),
            __DIR__.'/../database/migrations/2026_07_09_000010_create_flow_node_children_table.php' => $this->app->databasePath('migrations/2026_07_09_000010_create_flow_node_children_table.php'),
            __DIR__.'/../database/migrations/2026_07_09_000011_add_graph_to_laravel_flow_runs.php' => $this->app->databasePath('migrations/2026_07_09_000011_add_graph_to_laravel_flow_runs.php'),
            __DIR__.'/../database/migrations/2026_07_09_000012_create_flow_node_cache_table.php' => $this->app->databasePath('migrations/2026_07_09_000012_create_flow_node_cache_table.php'),
            __DIR__.'/../database/migrations/2026_08_23_000001_add_subject_to_flow_runs_table.php' => $this->app->databasePath('migrations/2026_08_23_000001_add_subject_to_flow_runs_table.php'),
            __DIR__.'/../database/migrations/2026_09_28_000001_add_active_ports_to_flow_run_nodes.php' => $this->app->databasePath('migrations/2026_09_28_000001_add_active_ports_to_flow_run_nodes.php'),
            __DIR__.'/../database/migrations/2026_09_28_000002_add_resume_at_to_flow_run_nodes.php' => $this->app->databasePath('migrations/2026_09_28_000002_add_resume_at_to_flow_run_nodes.php'),
            __DIR__.'/../database/migrations/2026_12_12_000001_add_v3_columns_to_flow_runs.php' => $this->app->databasePath('migrations/2026_12_12_000001_add_v3_columns_to_flow_runs.php'),
            __DIR__.'/../database/migrations/2026_12_12_000002_add_approvers_to_flow_approvals.php' => $this->app->databasePath('migrations/2026_12_12_000002_add_approvers_to_flow_approvals.php'),
            __DIR__.'/../database/migrations/2026_12_12_000003_create_flow_run_daily_stats_table.php' => $this->app->databasePath('migrations/2026_12_12_000003_create_flow_run_daily_stats_table.php'),
            __DIR__.'/../database/migrations/2026_12_30_000001_add_embedded_mode_columns.php' => $this->app->databasePath('migrations/2026_12_30_000001_add_embedded_mode_columns.php'),
        ], 'laravel-flow-migrations');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations/2026_12_30_000001_add_embedded_mode_columns.php' => $this->app->databasePath('migrations/2026_12_30_000001_add_embedded_mode_columns.php'),
            __DIR__.'/../database/migrations/2026_12_30_000002_embedded_idempotency_per_tenant.php' => $this->app->databasePath('migrations/2026_12_30_000002_embedded_idempotency_per_tenant.php'),
        ], 'laravel-flow-embedded-migrations');

        $this->commands([
            ApproveFlowCommand::class,
            RejectFlowCommand::class,
            DeliverWebhookOutboxCommand::class,
            PruneFlowRunsCommand::class,
            ReplayFlowRunCommand::class,
            NodeCatalogCommand::class,
            ExportFlowDefinitionCommand::class,
            ImportFlowDefinitionCommand::class,
            ForensicsCommand::class,
            TaintCommand::class,
            ResumeDueTimersCommand::class,
        ]);

        $this->app->booted(function (): void {
            $this->assertEmbeddedTenantColumn();
        });
    }

    private function assertEmbeddedTenantColumn(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        if (! EmbeddedMode::isEmbedded($config) || ! (bool) $config->get('laravel-flow.persistence.enabled', false)) {
            return;
        }

        $connection = $config->get('laravel-flow.default_storage');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;
        $tenantKey = EmbeddedMode::tenantKey($config);

        try {
            $schema = Schema::connection($connection);

            if (! $schema->hasTable('flow_runs')) {
                return;
            }

            TenantColumnGuard::require(true, $schema->hasColumn('flow_runs', $tenantKey), 'flow_runs', $tenantKey);
        } catch (PersistenceUnavailableException $e) {
            throw $e;
        } catch (Throwable) {
            // The connection is not ready yet (fresh install, missing driver).
            // The first embedded query raises the same explicit error.
        }
    }

    private function discoverNodes(NodeRegistry $registry, Container $app): void
    {
        /** @var mixed $configured */
        $configured = $app->make(ConfigRepository::class)->get('laravel-flow.nodes.discovery', []);
        $discovery = new NodeDiscovery;
        $configRegisteredTypes = array_keys($registry->all());

        foreach ($this->sanitizeDiscoveryRoots($configured) as $root) {
            foreach ($discovery->discover($root['path'], $root['namespace']) as $class) {
                if (in_array($this->declaredNodeType($class), $configRegisteredTypes, true)) {
                    // Config-registered handlers win over discovery: skip the
                    // shadowed class BEFORE validating it, so a malformed
                    // override target cannot fail application boot.
                    continue;
                }

                // Any duplicate surfacing from register() is now necessarily
                // discovery-vs-discovery: a definition error, fail fast.
                $registry->register($class);
            }
        }
    }

    /**
     * @param  class-string  $class
     */
    private function declaredNodeType(string $class): ?string
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(FlowNode::class);

        if ($attributes === []) {
            return null;
        }

        try {
            return $attributes[0]->newInstance()->type;
        } catch (Throwable) {
            // Malformed payload: fall through so register() raises the
            // canonical InvalidNodeDefinitionException.
            return null;
        }
    }

    /**
     * @return list<array{path: string, namespace: string}>
     */
    private function sanitizeDiscoveryRoots(mixed $configured): array
    {
        if (! is_array($configured)) {
            return [];
        }

        $roots = [];

        foreach ($configured as $root) {
            if (! is_array($root) || ! isset($root['path'], $root['namespace'])) {
                continue;
            }

            if (! is_string($root['path']) || ! is_string($root['namespace'])) {
                continue;
            }

            // Blank paths would make realpath('') resolve to the CWD and
            // scan the whole application; blank namespaces produce garbage
            // FQCNs. Both are misconfigurations: skip them. Store the
            // trimmed values so padded entries cannot silently no-op later
            // (realpath/class_exists would fail on the padded originals).
            $path = trim($root['path']);
            $namespace = trim($root['namespace']);

            if ($path === '' || trim($namespace, '\\') === '') {
                continue;
            }

            $roots[] = ['path' => $path, 'namespace' => $namespace];
        }

        $unique = [];

        foreach ($roots as $root) {
            $unique[$root['path'].'|'.$root['namespace']] = $root;
        }

        return array_values($unique);
    }

    private function configPath(string $file): string
    {
        // Avoid hard-binding to the global helper for testability.
        return function_exists('config_path')
            ? config_path($file)
            : $this->app->basePath('config/'.$file);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function compensationConcurrencyDriver(Container $app, array $config): ?ConcurrencyDriver
    {
        if (($config['compensation_strategy'] ?? 'reverse-order') !== 'parallel') {
            return null;
        }

        if (! class_exists(ConcurrencyManager::class)) {
            return null;
        }

        $driverName = (string) ($config['compensation_parallel_driver'] ?? 'process');

        try {
            $driver = $app->make(ConcurrencyManager::class)->driver($driverName);
        } catch (Throwable) {
            return null;
        }

        return $driver instanceof ConcurrencyDriver ? $driver : null;
    }
}
