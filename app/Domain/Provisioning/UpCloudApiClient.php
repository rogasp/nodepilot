<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class UpCloudApiClient
{
    public function __construct(private readonly ProviderCredentialResolver $credentialResolver) {}

    public function get(string $path, array $query = []): Response
    {
        return $this->request()->get($path, $query);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function post(string $path, array $payload = []): Response
    {
        return $this->request()->asJson()->post($path, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function put(string $path, array $payload = []): Response
    {
        return $this->request()->asJson()->put($path, $payload);
    }

    public function delete(string $path): Response
    {
        return $this->request()->delete($path);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl((string) config('services.upcloud.base_url', 'https://api.upcloud.com/1.3'))
            ->acceptJson()
            ->connectTimeout((int) config('services.upcloud.connect_timeout', 10))
            ->timeout((int) config('services.upcloud.timeout', 30))
            ->withToken($this->apiToken());
    }

    private function apiToken(): string
    {
        $token = trim((string) ($this->credentialResolver->credentials('upcloud')['token'] ?? ''));

        if ($token === '') {
            throw new ProvisioningException('The active UpCloud credential does not contain an API token.');
        }

        return $token;
    }
}
