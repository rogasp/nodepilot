<?php

namespace App\Providers;

use App\Domain\Provisioning\Drivers\HetznerCloudProvisioningDriver;
use App\Domain\Provisioning\Drivers\UpCloudProvisioningDriver;
use App\Domain\Provisioning\HetznerCloudProjectService;
use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderProjectManager;
use App\Domain\Provisioning\ProviderRegistry;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\ServerAdoptionManager;
use App\Domain\Provisioning\UpCloudProjectService;
use App\Domain\Ssh\CommandTransportResolver;
use App\Domain\Ssh\HybridSshCommandRunner;
use App\Domain\Ssh\ProcessSshCommandRunner;
use App\Domain\Ssh\SshCommandRunner;
use App\Models\DockerProject;
use App\Models\ProviderCredential;
use App\Models\Server;
use App\Models\SshKey;
use App\Policies\DockerProjectPolicy;
use App\Policies\ProviderCredentialPolicy;
use App\Policies\ServerPolicy;
use App\Policies\SshKeyPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CommandTransportResolver::class, function ($app): CommandTransportResolver {
            /** @var array{fallback?: string, preferences?: array<string, list<string>>} $config */
            $config = $app['config']->get('nodepilot.command_transport', []);

            return new CommandTransportResolver(
                transportPreferences: $config['preferences'] ?? [],
                fallbackTransport: $config['fallback'] ?? 'ssh',
            );
        });

        $this->app->singleton(ProcessSshCommandRunner::class);
        $this->app->tag([ProcessSshCommandRunner::class], 'nodepilot.command_transport_drivers');

        $this->app->singleton(HetznerCloudProvisioningDriver::class);
        $this->app->tag([HetznerCloudProvisioningDriver::class], 'nodepilot.provider_drivers');
        $this->app->singleton(UpCloudProvisioningDriver::class);
        $this->app->tag([UpCloudProvisioningDriver::class], 'nodepilot.provider_drivers');
        $this->app->singleton(HetznerCloudProjectService::class);
        $this->app->tag([HetznerCloudProjectService::class], 'nodepilot.provider_project_services');
        $this->app->singleton(UpCloudProjectService::class);
        $this->app->tag([UpCloudProjectService::class], 'nodepilot.provider_project_services');

        $this->app->singleton(ProviderRegistry::class, function ($app): ProviderRegistry {
            return new ProviderRegistry($app->tagged('nodepilot.provider_drivers'));
        });

        $this->app->singleton(ProvisioningManager::class, function ($app): ProvisioningManager {
            return new ProvisioningManager(
                $app->make(ProviderRegistry::class),
                $app->make(ProviderCatalog::class),
            );
        });

        $this->app->singleton(ServerAdoptionManager::class, function ($app): ServerAdoptionManager {
            return new ServerAdoptionManager($app->make(ProviderRegistry::class));
        });

        $this->app->singleton(ProviderProjectManager::class, function ($app): ProviderProjectManager {
            return new ProviderProjectManager($app->tagged('nodepilot.provider_project_services'));
        });

        $this->app->bind(SshCommandRunner::class, function ($app): SshCommandRunner {
            return new HybridSshCommandRunner(
                drivers: $app->tagged('nodepilot.command_transport_drivers'),
                resolver: $app->make(CommandTransportResolver::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(DockerProject::class, DockerProjectPolicy::class);
        Gate::policy(ProviderCredential::class, ProviderCredentialPolicy::class);
        Gate::policy(Server::class, ServerPolicy::class);
        Gate::policy(SshKey::class, SshKeyPolicy::class);
    }
}
