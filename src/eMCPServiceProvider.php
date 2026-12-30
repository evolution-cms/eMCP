<?php

declare(strict_types=1);

namespace EvolutionCMS\eMCP;

use EvolutionCMS\ServiceProvider;
use EvolutionCMS\eMCP\Console\Commands\eMcpListServersCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpSyncWorkersCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpTestCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpTokenCreateCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpSearchIndexCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpTokenListCommand;
use EvolutionCMS\eMCP\Console\Commands\eMcpTokenRevokeCommand;
use EvolutionCMS\eMCP\Middleware\EnsureApiJwt;
use EvolutionCMS\eMCP\Middleware\EnsureApiPat;
use EvolutionCMS\eMCP\Middleware\ImpersonateManagerUser;
use EvolutionCMS\eMCP\Middleware\EnsureMcpPermission;
use EvolutionCMS\eMCP\Middleware\EnsureMcpScopes;
use EvolutionCMS\eMCP\Middleware\RateLimitMcpRequests;
use EvolutionCMS\eMCP\Middleware\ResolveMcpActor;
use EvolutionCMS\eMCP\Services\AuditLogger;
use EvolutionCMS\eMCP\Services\DispatchWorkerRegistrar;
use EvolutionCMS\eMCP\Services\IdempotencyStore;
use EvolutionCMS\eMCP\Services\ManagerIdentity;
use EvolutionCMS\eMCP\Services\McpExecutionService;
use EvolutionCMS\eMCP\Services\OAuthBridge;
use EvolutionCMS\eMCP\Services\SecurityPolicy;
use EvolutionCMS\eMCP\Services\ServerRegistry;
use EvolutionCMS\eMCP\Services\TokenService;
use EvolutionCMS\eMCP\Services\ToolListNotifications;
use EvolutionCMS\eMCP\Services\Compact\ToolVectors;
use EvolutionCMS\eMCP\Services\ToolRegistry;
use EvolutionCMS\eMCP\Support\CustomConfigPath;
use EvolutionCMS\eMCP\Support\ExtrasWorkerEnvironment;
use EvolutionCMS\eMCP\Support\Redactor;
use EvolutionCMS\eMCP\Support\SettingsFile;
use Illuminate\Cache\FileStore;

class eMCPServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->loadPluginsFrom(dirname(__DIR__) . '/plugins/');

        $this->mergeConfigFrom(dirname(__DIR__) . '/config/eMCPSettings.php', 'cms.settings.eMCP');
        $this->registerLoggingChannel();
        $this->registerMiddlewareAliases();

        $this->app->singleton(ServerRegistry::class);
        $this->app->singleton(DispatchWorkerRegistrar::class);
        $this->app->singleton(SecurityPolicy::class);
        $this->app->singleton(IdempotencyStore::class);
        $this->app->singleton(TokenService::class);
        $this->app->singleton(ToolRegistry::class);
        $this->app->singleton(ToolListNotifications::class, function ($app): ToolListNotifications {
            $storage = defined('EVO_STORAGE_PATH')
                ? rtrim((string)EVO_STORAGE_PATH, '/\\')
                : base_path('core/storage');

            return new ToolListNotifications(
                new FileStore($app['files'], $storage . '/emcp/tool-catalog'),
                $app->make(ToolRegistry::class)
            );
        });
        $this->app->singleton(ToolVectors::class, static function (): ToolVectors {
            $storage = defined('EVO_STORAGE_PATH') ? rtrim((string)EVO_STORAGE_PATH, '/\\') : base_path('core/storage');

            return new ToolVectors($storage . '/emcp/tool-vectors.json', ToolVectors::embedder(...));
        });
        $this->app->singleton(ManagerIdentity::class);
        $this->app->singleton(Redactor::class, function () {
            $keys = config('cms.settings.eMCP.logging.redact_keys', []);
            return new Redactor(is_array($keys) ? $keys : []);
        });
        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(McpExecutionService::class);
        $this->app->register(\EvolutionCMS\eMCP\LaravelMcp\McpServiceProvider::class);
    }

    public function boot(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/mcp.php', 'mcp');
        $this->validateServerRegistry();

        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', 'eMCP');
        $this->loadViewsFrom(dirname(__DIR__) . '/views', 'eMCP');
        $this->publishSettingsFile();
        $this->loadMgrRoutes();
        $this->loadApiRoutes();
        OAuthBridge::register($this->app->make(ServerRegistry::class));

        if ($this->app->runningInConsole()) {
            ExtrasWorkerEnvironment::configure();
            $this->registerCommands();
            $this->publishResources();
        }

        $this->autoRegisterDispatchWorker();

        $this->app->booted(function (): void {
            if ($this->app->runningInConsole()) {
                $this->flattenPublishDirectories();
            }
        });
    }

    protected function registerCommands(): void
    {
        $this->commands([
            eMcpTestCommand::class,
            eMcpListServersCommand::class,
            eMcpSyncWorkersCommand::class,
            eMcpTokenCreateCommand::class,
            eMcpTokenListCommand::class,
            eMcpTokenRevokeCommand::class,
            eMcpSearchIndexCommand::class,
        ]);
    }

    protected function validateServerRegistry(): void
    {
        /** @var ServerRegistry $registry */
        $registry = $this->app->make(ServerRegistry::class);
        $registry->allEnabled();
    }

    protected function loadMgrRoutes(): void
    {
        $this->app->router->middlewareGroup('mgr', config('app.middleware.mgr', []));
        include dirname(__DIR__) . '/src/Http/mgrRoutes.php';
    }

    /**
     * Personal-access-token endpoint; only when `auth.mode` is `pat`, so sApi installs keep their routing untouched.
     */
    protected function loadApiRoutes(): void
    {
        if (!(bool)config('cms.settings.eMCP.enable', true) || !(bool)config('cms.settings.eMCP.mode.api', true)) {
            return;
        }

        if (strtolower(trim((string)config('cms.settings.eMCP.auth.mode', 'pat'))) !== 'pat') {
            return;
        }

        include dirname(__DIR__) . '/src/Http/apiRoutes.php';
    }

    protected function registerLoggingChannel(): void
    {
        $channels = (array)$this->app['config']->get('logging.channels', []);

        if (isset($channels['emcp'])) {
            return;
        }

        $path = defined('EVO_STORAGE_PATH')
            ? rtrim((string)EVO_STORAGE_PATH, '/\\') . '/logs/emcp.log'
            : base_path('core/storage/logs/emcp.log');

        $this->app['config']->set('logging.channels.emcp', [
            'driver' => 'daily',
            'name' => env('APP_NAME', 'evo'),
            'path' => $path,
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
        ]);
    }

    protected function registerMiddlewareAliases(): void
    {
        $router = $this->app->router;

        // Compatibility fallback for environments where "web" middleware group
        // is not pre-registered (required by sApi routes).
        $router->middlewareGroup('web', (array)config('app.middleware.web', []));

        // Compatibility fallback: some sApi builds define "sapi.access" in routes
        // but don't register its middleware alias in the service provider.
        if (class_exists(\Seiger\sApi\Http\Middleware\ApiAccessLogMiddleware::class)) {
            $router->aliasMiddleware('sapi.access', \Seiger\sApi\Http\Middleware\ApiAccessLogMiddleware::class);
        }

        $router->aliasMiddleware('emcp.permission', EnsureMcpPermission::class);
        $router->aliasMiddleware('emcp.jwt', EnsureApiJwt::class);
        $router->aliasMiddleware('emcp.pat', EnsureApiPat::class);
        $router->aliasMiddleware('emcp.impersonate', ImpersonateManagerUser::class);
        $router->aliasMiddleware('emcp.scope', EnsureMcpScopes::class);
        $router->aliasMiddleware('emcp.actor', ResolveMcpActor::class);
        $router->aliasMiddleware('emcp.rate', RateLimitMcpRequests::class);
    }

    protected function publishResources(): void
    {
        $this->publishes([
            dirname(__DIR__) . '/config/eMCPSettings.php' => $this->customConfigPath('cms/settings/eMCP.php'),
        ], 'emcp-config');

        $this->publishes([
            dirname(__DIR__) . '/config/mcp.php' => $this->customConfigPath('mcp.php'),
        ], 'emcp-mcp-config');

        $stubs = dirname(__DIR__) . '/stubs';
        if (is_dir($stubs)) {
            $this->publishes([
                $stubs . '/mcp-server.stub' => base_path('stubs/mcp-server.stub'),
                $stubs . '/mcp-tool.stub' => base_path('stubs/mcp-tool.stub'),
                $stubs . '/mcp-resource.stub' => base_path('stubs/mcp-resource.stub'),
                $stubs . '/mcp-prompt.stub' => base_path('stubs/mcp-prompt.stub'),
            ], 'emcp-stubs');
        }

        $langSource = dirname(__DIR__) . '/lang';
        if (is_dir($langSource)) {
            $langFiles = $this->collectPublishFiles($langSource, $this->resolveLangVendorPath('emcp'));
            if ($langFiles !== []) {
                $this->publishes($langFiles, 'emcp-lang');
            }
        }
    }

    protected function customConfigPath(string $path): string
    {
        return CustomConfigPath::to($path);
    }

    /**
     * A plain `composer require` never runs vendor:publish, so the site copy of the settings is
     * created on first boot: the manager settings page edits that file.
     */
    protected function publishSettingsFile(): void
    {
        try {
            if (SettingsFile::ensurePublished(SettingsFile::defaultSource(), SettingsFile::sitePath())) {
                SettingsFile::forgetCachedConfig();
            }
        } catch (\Throwable $e) {
            if (function_exists('logger')) {
                logger()->warning('eMCP: could not publish settings file: ' . $e->getMessage());
            }
        }
    }

    protected function autoRegisterDispatchWorker(): void
    {
        /** @var DispatchWorkerRegistrar $registrar */
        $registrar = $this->app->make(DispatchWorkerRegistrar::class);
        $registrar->sync();
    }

    protected function flattenPublishDirectories(): void
    {
        if (!class_exists(\Illuminate\Support\ServiceProvider::class)) {
            return;
        }

        $reflection = new \ReflectionClass(\Illuminate\Support\ServiceProvider::class);
        $publishesProperty = $reflection->getProperty('publishes');
        $publishesProperty->setAccessible(true);
        $publishGroupsProperty = $reflection->getProperty('publishGroups');
        $publishGroupsProperty->setAccessible(true);

        $publishes = $publishesProperty->getValue();
        $publishGroups = $publishGroupsProperty->getValue();

        foreach ($publishes as $provider => $paths) {
            $publishes[$provider] = $this->expandPublishPaths($paths);
        }

        foreach ($publishGroups as $group => $paths) {
            $publishGroups[$group] = $this->expandPublishPaths($paths);
        }

        $publishesProperty->setValue(null, $publishes);
        $publishGroupsProperty->setValue(null, $publishGroups);
    }

    protected function expandPublishPaths(array $paths): array
    {
        $expanded = [];

        foreach ($paths as $from => $to) {
            if (is_dir($from)) {
                $files = $this->collectPublishFiles($from, $to);
                if ($files !== []) {
                    $expanded = array_merge($expanded, $files);
                    continue;
                }
            }
            $expanded[$from] = $to;
        }

        return $expanded;
    }

    protected function collectPublishFiles(string $sourceDir, string $targetDir): array
    {
        if (!is_dir($sourceDir)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS)
        );

        $sourceDir = rtrim($sourceDir, DIRECTORY_SEPARATOR);
        $targetDir = rtrim($targetDir, DIRECTORY_SEPARATOR);

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $relative = substr($path, strlen($sourceDir) + 1);
            $files[$path] = $targetDir . DIRECTORY_SEPARATOR . $relative;
        }

        return $files;
    }

    protected function resolveLangVendorPath(string $package): string
    {
        $base = base_path('lang/vendor');
        if (!is_dir($base)) {
            $base = base_path('resources/lang/vendor');
        }

        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $package;
    }
}
