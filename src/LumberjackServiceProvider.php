<?php

declare(strict_types=1);

namespace ExeQue\Lumberjack;

use Closure;
use ExeQue\Lumberjack\Activity\ActivityActors;
use ExeQue\Lumberjack\Ai\AiCallRecorder;
use ExeQue\Lumberjack\Ai\AiContext;
use ExeQue\Lumberjack\Ai\LaravelAi\RecordsLaravelAi;
use ExeQue\Lumberjack\Ai\Prism\RecordingPrismManager;
use ExeQue\Lumberjack\Boost\LumberjackSetupPrompt;
use ExeQue\Lumberjack\Console\AgentCommand;
use ExeQue\Lumberjack\Console\DataSourcesTestCommand;
use ExeQue\Lumberjack\Console\HealthCommand;
use ExeQue\Lumberjack\Console\InstallCommand;
use ExeQue\Lumberjack\Console\SourcemapsCommand;
use ExeQue\Lumberjack\Console\TerminateCommand;
use ExeQue\Lumberjack\Console\TestCommand;
use ExeQue\Lumberjack\DataSources\DataSourceEndpoint;
use ExeQue\Lumberjack\DataSources\DataSourceRegistry;
use ExeQue\Lumberjack\DataSources\Http\DataSourcesController;
use ExeQue\Lumberjack\DataSources\Http\VerifyPullSignature;
use ExeQue\Lumberjack\Health\HealthRegistry;
use ExeQue\Lumberjack\Health\HealthStates;
use ExeQue\Lumberjack\Listeners\RecordsActivity;
use ExeQue\Lumberjack\Listeners\RecordsCommands;
use ExeQue\Lumberjack\Listeners\RecordsLaravelEvents;
use ExeQue\Lumberjack\Listeners\RecordsLivewire;
use ExeQue\Lumberjack\Listeners\RecordsScheduledTasks;
use ExeQue\Lumberjack\Listeners\RecordsSpans;
use ExeQue\Lumberjack\Listeners\ReportsMaintenance;
use ExeQue\Lumberjack\Logging\LumberjackHandler;
use ExeQue\Lumberjack\Release\StackReleaseResolver;
use ExeQue\Lumberjack\Support\CallerLocation;
use ExeQue\Lumberjack\Support\Client;
use ExeQue\Lumberjack\Support\ExceptionContext;
use ExeQue\Lumberjack\Support\ExceptionPresenter;
use ExeQue\Lumberjack\Support\LaravelHttpStack;
use ExeQue\Lumberjack\Support\QueueWorkers;
use ExeQue\Lumberjack\Support\RecordingRules;
use ExeQue\Lumberjack\Support\Safely;
use ExeQue\Lumberjack\Support\Scrubber;
use ExeQue\Lumberjack\Webhooks\Handlers;
use ExeQue\Lumberjack\Webhooks\WebhookController;
use ExeQue\LumberjackAgent\AgentClient;
use ExeQue\LumberjackAgent\ProjectFingerprint;
use ExeQue\LumberjackAgent\Sender;
use GuzzleHttp\Client as Guzzle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Laravel\Ai\Events\StepCompleted;
use Monolog\Logger;
use Prism\Prism\PrismManager;
use Throwable;

class LumberjackServiceProvider extends ServiceProvider
{
    /** How long a health run may hold the scheduler's overlap lock. */
    public const int HEALTH_LOCK_MINUTES = 5;

    private bool $recording = false;

    /** @var array<string, true> problems said once a day, asked about once per process */
    private static array $said = [];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/lumberjack.php', 'lumberjack');

        $this->app->singleton(AgentClient::class, fn (): AgentClient => new AgentClient(
            $this->string('agent.host') ?? '127.0.0.1',
            (int) config('lumberjack.agent.port', 2407),
            key: ProjectFingerprint::agentKey($this->string('token'), $this->string('agent.key')),
            spoolPath: $this->string('agent.app_spool_path'),
            spoolMaxBytes: (int) config('lumberjack.agent.app_spool_max_bytes', AgentClient::SPOOL_MAX_BYTES),
        ));

        $this->app->singleton(RecordingRules::class, fn (): RecordingRules => RecordingRules::fromConfig((array) config('lumberjack', [])));

        $this->app->singleton(Scrubber::class, fn (): Scrubber => Scrubber::fromConfig((array) config('lumberjack.scrub', [])));

        $this->app->singleton(ExceptionContext::class, fn (Application $app): ExceptionContext => new ExceptionContext($app->make(Scrubber::class)));

        $this->app->singleton(Recorder::class, fn (Application $app): Recorder => new Recorder(
            $app->make(AgentClient::class),
            new ExceptionPresenter($this->string('base_path') ?? $app->basePath()),
            $app->make(ExceptionContext::class),
            $app->make(RecordingRules::class),
            [
                'environment' => $this->string('environment'),
                // Worked out at the first flush, not on every boot.
                'release' => fn (): ?string => $app->make('lumberjack.release'),
                'project' => ProjectFingerprint::of($this->string('token')),
            ],
            (bool) config('lumberjack.enabled', true),
            $app->make(Scrubber::class),
        ));

        $this->app->singleton(AiContext::class, fn (Application $app): AiContext => $app->make(Recorder::class)->aiContext());
        $this->app->singleton(AiCallRecorder::class, fn (Application $app): AiCallRecorder => new AiCallRecorder(
            $app->make(Recorder::class),
            $app->make(RecordingRules::class)->ai,
            $app->make(ExceptionContext::class),
        ));

        // LUMBERJACK_RELEASE, else what the configured resolver works out.
        $this->app->singleton('lumberjack.release', function (Application $app): ?string {
            if ($this->string('release') !== null) {
                return $this->string('release');
            }

            try {
                return StackReleaseResolver::make($app, config('lumberjack.release_resolver'), $this->string('base_path') ?? $app->basePath())?->resolve();
            } catch (Throwable $e) {
                Safely::problem('Lumberjack could not work out the release: '.$e->getMessage());

                return null;
            }
        });

        $this->app->singleton(Handlers::class);
        $this->app->singleton(QueueWorkers::class, fn (Application $app): QueueWorkers => new QueueWorkers($app->make('cache')->store()));

        $this->app->singleton(DataSourceRegistry::class, fn (Application $app): DataSourceRegistry => new DataSourceRegistry($app, (array) config('lumberjack.data_sources.sources', [])));

        $this->app->singleton(HealthRegistry::class, fn (Application $app): HealthRegistry => new HealthRegistry($app, (array) config('lumberjack.health.checks', [])));

        $this->app->singleton(ActivityActors::class, fn (Application $app): ActivityActors => new ActivityActors(
            $app->make(HttpFactory::class),
            $this->string('url') ?? '',
            $this->string('token'),
        ));

        $this->app->singleton(HealthStates::class, fn (Application $app): HealthStates => new HealthStates(
            $app->make(CacheFactory::class),
            $app->make(HttpFactory::class),
            $app->make(Dispatcher::class),
            $this->string('url') ?? '',
            $this->string('token'),
            $this->string('environment'),
            $this->string('health.states.store'),
            (int) config('lumberjack.health.states.ttl', 30),
            (bool) config('lumberjack.health.states.pull', true),
            (int) config('lumberjack.health.states.memo', 5),
            // In a web request a pull waits until the response is sent.
            $app->runningInConsole() ? null : fn (Closure $pull) => $app->terminating(Safely::wrap($pull)),
        ));

        $this->app->singleton(BrowserScript::class, fn (Application $app): BrowserScript => new BrowserScript(
            $app->make(Recorder::class),
            $this->string('url') ?? '',
            $this->string('public_key'),
            $this->string('environment'),
            (bool) config('lumberjack.announce', false),
            (bool) config('lumberjack.browser_user', false),
        ));
    }

    public function boot(): void
    {
        $enabled = (bool) config('lumberjack.enabled', true);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/lumberjack.php' => config_path('lumberjack.php')], 'lumberjack-config');
            // Also when turned off: they say so and do nothing.
            $this->commands([DataSourcesTestCommand::class, AgentCommand::class, TerminateCommand::class, TestCommand::class, HealthCommand::class, InstallCommand::class, SourcemapsCommand::class]);

            AboutCommand::add('Lumberjack', fn (): array => [
                'Version' => Client::version(),
                'Enabled' => AboutCommand::format($enabled, console: fn (bool $value): string => $value ? '<fg=green;options=bold>ENABLED</>' : 'OFF'),
                'URL' => $this->string('url') ?? '',
                'Environment' => $this->string('environment') ?? '',
            ]);

            // The setup skill as a prompt of Boost's MCP server, usable without installing it.
            if (class_exists(\Laravel\Boost\Mcp\Boost::class)) {
                config(['boost.mcp.prompts.include' => array_values(array_unique([...(array) config('boost.mcp.prompts.include', []), LumberjackSetupPrompt::class]))]);
            }
        }

        // Also when turned off, so @lumberjack still compiles (to nothing) and a log channel
        // with the lumberjack driver still works (and drops what it gets).
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            // @lumberjack, or @lumberjack($nonce) for a Content-Security-Policy with nonces.
            $blade->directive('lumberjack', fn (string $nonce = ''): string => '<?php echo app(\\'.BrowserScript::class.'::class)->render('.$nonce.'); ?>');
        });

        // Not a NullHandler when turned off: that one ends the line, so the channels after this one
        // in a stack would get nothing, and Lumberjack::fake() would see no log lines.
        $this->callAfterResolving('log', function (LogManager $log): void {
            $log->extend('lumberjack', fn (Application $app, array $config): Logger => new Logger('lumberjack', [
                new LumberjackHandler($app->make(Recorder::class), $config['channel'] ?? null, $config['level'] ?? 'debug'),
            ]));
        });

        // Off means off: no listeners, no scheduled checks, no webhook route, nothing resolved.
        if (! $enabled) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->scheduleHealthChecks();
        }

        // Only when turned on. Every standard method, so that only the check answers and a POST cannot
        // tell the path exists by a 405. The token is read per request. Outside the web group;
        // the configured middleware runs after the check.
        if ((bool) config('lumberjack.data_sources.enabled', false)) {
            Route::match([...Router::$verbs, 'TRACE', 'CONNECT'], $this->string('data_sources.path') ?? DataSourceEndpoint::DEFAULT_PATH, DataSourcesController::class)
                ->middleware([VerifyPullSignature::class, ...array_values((array) config('lumberjack.data_sources.middleware', []))])
                ->name('lumberjack.data-sources');
        }

        // Only when turned on. Outside the web middleware group, so no session or CSRF;
        // the signature is the check.
        if ((bool) config('lumberjack.webhook.enabled', false)) {
            Route::post($this->string('webhook.path') ?? 'lumberjack/webhook', WebhookController::class)->name('lumberjack.webhook');
        }

        // Config the app wrote (rules, scrub patterns, release resolvers) is read here; a
        // mistake in it costs the recording, never the app's boot.
        $this->startRecording();
    }

    /**
     * Subscribes the listeners that record, once.
     */
    public function startRecording(): void
    {
        if ($this->recording) {
            return;
        }

        $this->recording = true;
        Safely::run($this->record(...));
    }

    /**
     * Subscribes the listeners that record.
     */
    private function record(): void
    {
        $recorder = $this->app->make(Recorder::class);
        $rules = $this->app->make(RecordingRules::class);

        if ($rules->exceptions) {
            $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler) use ($recorder): void {
                if (method_exists($handler, 'reportable')) {
                    $handler->reportable(function (Throwable $e) use ($recorder): void {
                        Safely::run($recorder->exception(...), $e);
                    });
                }
            });
        }

        $events = $this->app->make('events');
        $context = $this->app->make(ExceptionContext::class);
        $events->listen(RouteMatched::class, Safely::wrap(fn (RouteMatched $e) => $context->serving($e->request)));
        // Octane's workers run in the console; exceptions still carry the request being served.
        $events->listen(RecordsLaravelEvents::OCTANE_REQUEST_RECEIVED, Safely::wrap(fn (object $e) => $context->serving(property_exists($e, 'request') && $e->request instanceof Request ? $e->request : null)));
        $events->listen(RecordsLaravelEvents::OCTANE_REQUEST_TERMINATED, Safely::wrap(function () use ($context, $recorder): void {
            $context->serving(null);
            $recorder->flush();
        }));

        // Each worker's sign of life, for how many work each queue; a long job never loops.
        $events->listen(Looping::class, Safely::wrap(fn (Looping $e) => $this->app->make(QueueWorkers::class)->beat($e->connectionName, $e->queue)));
        $events->listen(WorkerStopping::class, Safely::wrap(fn () => $this->app->make(QueueWorkers::class)->stop()));
        $events->listen(JobProcessing::class, Safely::wrap(function (JobProcessing $e) use ($recorder, $context): void {
            if ($e->connectionName !== 'sync') {
                $this->app->make(QueueWorkers::class)->beat($e->connectionName, $e->job->getQueue(), ($e->job->timeout() ?? 60) + 30);
            }

            // A job of its own (sync, deferred and background ones run inside the request or
            // a process of their own): no request is served, and no stream scope carries over.
            if (! $e->job instanceof SyncJob) {
                $context->serving(null);
                $recorder->aiContext()->clear();
            }
        }));

        // An event class that tracks itself (TracksLumberjackActivity or #[RecordsLumberjackActivity]).
        $activities = new RecordsActivity($recorder);
        $events->listen('*', Safely::wrap(fn (string $name, array $payload) => $activities->handle($name, $payload)));

        $livewire = $rules->requests && $rules->livewire && RecordsLivewire::available() ? new RecordsLivewire($recorder) : null;
        $livewire?->listen();
        $events->subscribe($requests = new RecordsLaravelEvents($recorder, $rules, new CallerLocation($this->string('base_path') ?? $this->app->basePath(), __DIR__), $livewire));
        $events->subscribe(new RecordsScheduledTasks($recorder, $rules));
        $events->subscribe(new RecordsSpans($recorder, (array) config('lumberjack.spans', [])));

        // Redis only reports its commands when asked to.
        if (config('lumberjack.spans.redis') && $this->app->bound('redis')) {
            $this->app->make('redis')->enableEvents();
        }

        if ((bool) config('lumberjack.maintenance.enabled', true)) {
            $url = $this->string('url');
            $token = $this->string('token');
            $minutes = config('lumberjack.maintenance.expected_minutes');

            $events->subscribe(new ReportsMaintenance(
                $recorder,
                fn (): ?Sender => $url !== null && $token !== null
                    ? new Sender($url, $token, min(ReportsMaintenance::MAX_TIMEOUT, max(1, (int) config('lumberjack.agent.send_timeout', Sender::TIMEOUT))), new Guzzle(['handler' => LaravelHttpStack::for($this->app->make(HttpFactory::class)), 'allow_redirects' => false]))
                    : null,
                $this->string('environment'),
                is_numeric($minutes) ? (int) $minutes : null,
            ));
        }

        // On its own: a failure here never costs the commands and the flush below.
        if ($rules->ai) {
            Safely::run($this->recordAi(...), $rules);
        }

        $events->subscribe($commands = new RecordsCommands($recorder, $rules, $this->scheduledCommands(...)));

        // Inside the app's terminate: whatever goes wrong here stays here.
        $this->app->terminating(Safely::wrap($commands->finishOpen(...)));
        $this->app->terminating(Safely::wrap($requests->finishStream(...)));
        $this->app->terminating(Safely::wrap($recorder->flush(...)));
    }

    /**
     * AI calls from Laravel AI and Prism, each only when it is installed and turned on.
     */
    private function recordAi(RecordingRules $rules): void
    {
        $ai = $this->app->make(AiCallRecorder::class);

        if ($rules->aiLaravelAi && class_exists(StepCompleted::class)) {
            $this->app->make('events')->subscribe($laravelAi = new RecordsLaravelAi($ai));
            // Before the flush registered after this: what a request left open goes with it.
            $this->app->terminating(Safely::wrap($laravelAi->recordOpen(...)));
        }

        if (! $rules->aiPrism || ! class_exists(PrismManager::class)) {
            return;
        }

        // Worked out when the manager is first made (rebinding() below makes it at boot when
        // Prism is bound), once. A newer Prism may add base methods the decorator does not
        // forward: left alone, and said.
        $supported = null;
        $wrap = function (PrismManager $manager, Application $app) use ($ai, &$supported): PrismManager {
            if (! ($supported ??= $this->prismSupported())) {
                return $manager;
            }

            return RecordingPrismManager::wraps($manager) ? $manager : new RecordingPrismManager($manager, $ai, $app);
        };

        $this->app->extend(PrismManager::class, $wrap);

        // Prism::fake() swaps the manager in with instance(), which skips extenders.
        $this->app->rebinding(PrismManager::class, function (Application $app, PrismManager $manager) use ($wrap): void {
            if (($wrapped = $wrap($manager, $app)) !== $manager) {
                $app->instance(PrismManager::class, $wrapped);
            }
        });
    }

    private function prismSupported(): bool
    {
        $version = RecordingPrismManager::installedVersion();

        if (RecordingPrismManager::supports($version)) {
            return true;
        }

        $this->sayOncePerDay('prism-version:'.$version, 'Prism '.($version ?? '(unknown version)').' is not a version this SDK was tested with ('.RecordingPrismManager::SUPPORTED_FROM.' to 0.103); its AI calls are not recorded, update exeque/laravel-lumberjack or record them with Lumberjack::aiUsage().');

        return false;
    }

    /** Forgets what this process said, as a new one would; for tests. */
    public static function flushState(): void
    {
        self::$said = [];
        Safely::flushState();
    }

    /**
     * A problem every process would meet, said once a day across them (the cache shared),
     * else once per process.
     */
    private function sayOncePerDay(string $key, string $message): void
    {
        // Once per process at most, so the cache is asked once.
        if (isset(self::$said[$key])) {
            return;
        }

        self::$said[$key] = true;

        try {
            if (! $this->app->make(CacheFactory::class)->store()->add('lumberjack:problem:'.$key, true, 86400)) {
                return;
            }
        } catch (Throwable) {
            // No cache: Safely says it once per process.
        }

        Safely::problem($message);
    }

    /**
     * Runs lumberjack:health from the app's scheduler, once checks are registered. A
     * broken health config never stops the app's own scheduled tasks.
     */
    private function scheduleHealthChecks(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            try {
                $cron = $this->string('health.schedule');

                if ($cron === null || $this->app->make(HealthRegistry::class)->isEmpty()) {
                    return;
                }

                // The overlap lock expires after a few minutes, not Laravel's default day: a run
                // killed mid-way (a deploy, the OOM killer) never releases it, and checks would
                // stop for a day. Checks time out long before this.
                $event = $schedule->command(HealthCommand::class)->cron($cron)->withoutOverlapping(self::HEALTH_LOCK_MINUTES)->runInBackground();

                if ((bool) config('lumberjack.health.one_server', true)) {
                    $event->onOneServer();
                }
            } catch (Throwable $e) {
                Safely::problem('Lumberjack could not schedule its health checks: '.$e->getMessage());
            }
        });
    }

    private function string(string $key): ?string
    {
        $value = config('lumberjack.'.$key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Whether the app's scheduler runs this command, so its run takes the scheduler's
     * sample rate. Looked up once per process, and only when a command starts.
     */
    private function scheduledCommands(string $name): bool
    {
        static $names = null;

        if ($names === null) {
            try {
                $names = [];

                foreach ($this->app->make(Schedule::class)->events() as $event) {
                    if (is_string($event->command) && preg_match("/artisan'?\\s+'?([^\\s']+)/", $event->command, $match) === 1) {
                        $names[$match[1]] = true;
                    }
                }
            } catch (Throwable) {
                $names = [];
            }
        }

        return isset($names[$name]);
    }
}
