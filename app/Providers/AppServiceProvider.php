<?php

namespace App\Providers;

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
        $this->app->bind(SshCommandRunner::class, ProcessSshCommandRunner::class);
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
