<?php

namespace App\Providers;

use App\Domain\Ssh\CommandTransportResolver;
use App\Domain\Ssh\HybridSshCommandRunner;
use App\Domain\Ssh\ProcessSshCommandRunner;
use App\Domain\Ssh\SshCommandRunner;
use App\Models\DockerProject;
use App\Models\Server;
use App\Models\SshKey;
use App\Policies\DockerProjectPolicy;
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
        Gate::policy(Server::class, ServerPolicy::class);
        Gate::policy(SshKey::class, SshKeyPolicy::class);
    }
}
