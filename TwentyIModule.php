<?php

namespace Modules\Servers\TwentyI;

use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Servers\AbstractServerModule;

/**
 * 20i (reseller hosting) server module for PNLCS.
 *
 * Install: modules/Servers/TwentyI/{TwentyIModule.php,pnlcs.json}. The manifest
 * name ("twentyi") must equal getModuleName(): servers are matched by type.
 *
 * Server form:
 *   - API token (access hash): the 20i *combined* API key, "generalKey+oauthKey",
 *     from https://my.20i.com/reseller/api. The password field is accepted too.
 *   - Username: not used.
 *
 * Product config (config_options): "package_name" (what the product form saves
 * when a package is picked from listPackages()), or "twentyi_type" / "type_code",
 * holds the 20i package type code.
 * Optional "twentyi_location": "dc_location-lhr" (UK) or "dc_location-dfw" (USA).
 */
class TwentyIModule extends AbstractServerModule
{
    private const API_URL = 'https://api.20i.com/';

    private const AUTH_URL = 'https://auth-api.20i.com:3000/';

    private const PANEL_URL = 'https://www.stackcp.com/';

    /** Product config keys that can hold the 20i package type code, in order of preference. */
    private const TYPE_KEYS = ['twentyi_type', 'type_code', 'package_name'];

    public function getModuleName(): string
    {
        return 'twentyi';
    }

    public function getConfigFields(): array
    {
        return [
            ['name' => 'api_token', 'label' => '20i Combined API Key (general+oauth)', 'type' => 'password'],
        ];
    }

    // -------------------------------------------------------------------------
    // HTTP helpers
    // -------------------------------------------------------------------------

    /**
     * The combined key is "servicesKey+authKey". The services key drives the
     * reseller API; the auth key is only needed for single sign-on.
     *
     * @return array{0: string, 1: string}
     */
    private function keys(Server $server): array
    {
        $raw = trim((string) ($server->access_hash ?: $server->password));
        [$services, $auth] = array_pad(explode('+', $raw, 2), 2, '');

        return [trim($services), trim($auth)];
    }

    /**
     * One raw request. 20i wants "Authorization: Bearer base64(key)".
     *
     * @return mixed Decoded JSON, or null on a 404 (the 20i client does the same).
     *
     * @throws \RuntimeException on transport errors and HTTP 4xx/5xx other than 404.
     */
    private function request(string $method, string $baseUrl, string $path, string $key, array $data = []): mixed
    {
        if ($key === '') {
            throw new \RuntimeException('20i API key is not configured on the server.');
        }

        $url = $baseUrl.ltrim($path, '/');

        $http = Http::withHeaders([
            'Authorization' => 'Bearer '.base64_encode($key),
            'User-Agent' => '20iPNLCS/1.0',
        ])->timeout(60)->acceptJson();

        $resp = match (strtoupper($method)) {
            'GET' => $http->get($url, $data),
            'POST' => $http->asJson()->post($url, $data),
            default => throw new \InvalidArgumentException("Unsupported method {$method}"),
        };

        if ($resp->status() === 404) {
            return null;
        }

        if (! $resp->successful()) {
            $body = $resp->body();
            Log::error('TwentyIModule HTTP error', ['url' => $url, 'status' => $resp->status(), 'body' => $body]);

            throw new \RuntimeException(
                "20i API HTTP error {$resp->status()}".($body !== '' && strlen($body) < 1024 ? ": {$body}" : '')
            );
        }

        return $resp->json();
    }

    /**
     * Reseller API call in the shape CPanelModule::call() uses.
     *
     * @return array{success: bool, message: string, raw: mixed}
     */
    private function call(Server $server, string $method, string $path, array $data = []): array
    {
        try {
            $json = $this->request($method, self::API_URL, $path, $this->keys($server)[0], $data);

            return ['success' => true, 'message' => 'OK', 'raw' => $json];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage(), 'raw' => null];
        }
    }

    // -------------------------------------------------------------------------
    // Lookups
    // -------------------------------------------------------------------------

    /**
     * The 20i package type code for a service's product.
     */
    private function typeCode(Service $service): ?string
    {
        // getRemotePackage() only knows package_name / panelica_plan_id /
        // cpanel_package, so our own keys are read first. A blank value is
        // skipped by planFrom().
        return self::planFrom($this->productConfig($service), self::TYPE_KEYS);
    }

    /**
     * Finds the 20i "stack user" for a client by email, creating it when there
     * is none. 20i's own module keeps this in a client custom field; looking it
     * up by email avoids needing one.
     *
     * @throws \RuntimeException
     */
    private function stackUserFor(Server $server, $client): string
    {
        $email = (string) data_get($client, 'email');

        $found = $this->call($server, 'GET', '/reseller/*/susers');
        if ($found['success']) {
            foreach (($found['raw']['users'] ?? []) as $ref => $user) {
                if (strcasecmp((string) ($user['name'] ?? ''), $email) === 0) {
                    return (string) $ref;
                }
            }
        }

        $fullName = data_get($client, 'name')
            ?: trim(data_get($client, 'first_name', '').' '.data_get($client, 'last_name', ''));
        $country = strtoupper((string) data_get($client, 'country'));

        $created = $this->call($server, 'POST', '/reseller/*/susers', [
            'newUser' => [
                'person_name' => $fullName,
                'company_name' => data_get($client, 'company_name') ?: data_get($client, 'company'),
                'address' => implode("\n", array_filter([
                    data_get($client, 'address1') ?: data_get($client, 'address'),
                    data_get($client, 'address2'),
                ])),
                'city' => data_get($client, 'city'),
                'sp' => data_get($client, 'state'),
                'pc' => data_get($client, 'postcode') ?: data_get($client, 'zip'),
                'cc' => strlen($country) === 2 ? $country : null,
                'voice' => data_get($client, 'phone'),
                'notes' => null,
                'billing_ref' => null,
                'email' => $email,
                'nominet_contact_type' => null,
            ],
        ]);

        $ref = (string) ($created['raw']['result']['ref'] ?? '');

        if (! $created['success'] || ! preg_match('/^stack-user:\d+$/', $ref)) {
            throw new \RuntimeException("Could not create 20i stack user: {$created['message']}");
        }

        return $ref;
    }

    /**
     * The 20i package id for a service: stored at creation, or looked up by
     * domain name for services that were imported without it.
     */
    private function packageId(Server $server, Service $service): ?string
    {
        $data = $this->getModuleData($service);
        $id = (string) ($data['twentyi_package_id'] ?? '');

        if ($id !== '' && $id !== '*') {
            return $id;
        }

        if (! $service->domain) {
            return null;
        }

        $result = $this->call($server, 'GET', '/package/'.rawurlencode($service->domain));
        $found = (string) ($result['raw']['id'] ?? '');

        if ($found === '') {
            return null;
        }

        $this->setModuleData($service, ['twentyi_package_id' => $found]);

        return $found;
    }

    // -------------------------------------------------------------------------
    // Interface implementation
    // -------------------------------------------------------------------------

    public function create(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No 20i server configured.');
        }

        $client = $service->client;
        $domain = $service->domain;

        if (! $client || ! $domain) {
            return $this->buildResult(false, 'Service is missing client or domain.');
        }

        $typeCode = $this->typeCode($service);
        if (! $typeCode) {
            return $this->buildResult(false, 'Product does not have a 20i package type configured.');
        }

        $data = $this->getModuleData($service);
        if (! empty($data['twentyi_package_id']) && $data['twentyi_package_id'] !== '*') {
            return $this->buildResult(false, "Service already has 20i package {$data['twentyi_package_id']}.");
        }

        try {
            $stackUser = $this->stackUserFor($server, $client);
        } catch (\Throwable $e) {
            return $this->buildResult(false, '20i account creation failed: '.$e->getMessage());
        }

        $config = $this->productConfig($service);
        $payload = [
            'type' => $typeCode,
            'domain_name' => $domain,
            'extra_domain_names' => [],
            'stackUser' => $stackUser,
        ];
        if (! empty($config['twentyi_location'])) {
            $payload['location'] = $config['twentyi_location'];
        }

        $result = $this->call($server, 'POST', '/reseller/*/addWeb', $payload);
        $packageId = (string) ($result['raw']['result'] ?? '');

        if (! $result['success'] || $packageId === '') {
            return $this->buildResult(false, "20i account creation failed: {$result['message']}");
        }

        $this->setModuleData($service, [
            'twentyi_package_id' => $packageId,
            'twentyi_stack_user' => $stackUser,
        ]);
        $service->update(['status' => 'active']);

        $out = $this->buildResult(true, '20i package created successfully.', ['twentyi_package_id' => $packageId]);
        $this->logAction($service, 'create', $out);

        return $out;
    }

    public function suspend(Service $service, string $reason = ''): array
    {
        return $this->setStatus($service, false, 'suspend', $reason);
    }

    public function unsuspend(Service $service): array
    {
        return $this->setStatus($service, true, 'unsuspend');
    }

    private function setStatus(Service $service, bool $enabled, string $action, string $reason = ''): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No 20i server configured.');
        }

        $packageId = $this->packageId($server, $service);
        if (! $packageId) {
            return $this->buildResult(false, '20i package ID not found for this service.');
        }

        $result = $this->call($server, 'POST', "/package/{$packageId}/userStatus", [
            'subservices' => ['default' => $enabled],
        ]);

        if (! $result['success']) {
            return $this->buildResult(false, ucfirst($action)." failed: {$result['message']}");
        }

        if ($enabled) {
            $service->update(['status' => 'active', 'suspension_date' => null, 'suspension_reason' => null]);
            $out = $this->buildResult(true, '20i package unsuspended.');
        } else {
            $service->update(['status' => 'suspended', 'suspension_date' => now(), 'suspension_reason' => $reason]);
            $out = $this->buildResult(true, '20i package suspended.');
        }
        $this->logAction($service, $action, $out);

        return $out;
    }

    public function terminate(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No 20i server configured.');
        }

        $packageId = $this->packageId($server, $service);
        if (! $packageId) {
            return $this->buildResult(false, '20i package ID not found for this service.');
        }

        $result = $this->call($server, 'POST', '/reseller/*/updatePackage', [
            'id' => [$packageId],
            'delete-id' => [$packageId],
        ]);

        if (! $result['success']) {
            return $this->buildResult(false, "Terminate failed: {$result['message']}");
        }

        $service->update(['status' => 'terminated', 'termination_date' => now()]);
        $out = $this->buildResult(true, '20i package terminated.');
        $this->logAction($service, 'terminate', $out);

        return $out;
    }

    /**
     * 20i packages have no account password: access to StackCP is through a
     * stack user and single sign-on. Kept so callers get a clear answer rather
     * than a missing-method error.
     */
    public function changePassword(Service $service, string $newPassword): array
    {
        return $this->buildResult(false, '20i packages have no account password; use single sign-on to open StackCP.');
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No 20i server configured.');
        }

        $packageId = $this->packageId($server, $service);
        if (! $packageId) {
            return $this->buildResult(false, '20i package ID not found for this service.');
        }

        $config = is_string($newPackage['config_options'] ?? null)
            ? json_decode($newPackage['config_options'], true)
            : ($newPackage['config_options'] ?? []);
        $typeCode = self::planFrom(is_array($config) ? $config : [], self::TYPE_KEYS);

        if (! $typeCode) {
            return $this->buildResult(false, 'New product does not have a 20i package type configured.');
        }

        $result = $this->call($server, 'POST', '/reseller/*/updatePackage', [
            'id' => [$packageId],
            'packageBundleTypes' => [$packageId => $typeCode],
        ]);

        // 20i answers with an empty result when the type is unknown or on a
        // different platform to the current package.
        if (! $result['success'] || empty($result['raw']['result'])) {
            $why = $result['success']
                ? 'check the new type code exists and is on the same platform as the current package'
                : $result['message'];

            return $this->buildResult(false, "Package change failed: {$why}");
        }

        $out = $this->buildResult(true, 'Package changed successfully.');
        $this->logAction($service, 'changePackage', $out);

        return $out;
    }

    /**
     * Disk and bandwidth for every active service on this server.
     *
     * Usage is per package in 20i (no bulk endpoint), so this costs one list
     * call plus two per active service. Only packages PNLCS provisioned are
     * queried. Limits of "INF" are stored as 0, meaning unlimited.
     */
    public function usageUpdate(Server $server): array
    {
        $services = Service::where('server_id', $server->id)
            ->where('status', 'active')
            ->get();

        if ($services->isEmpty()) {
            return ['updated' => 0, 'errors' => 0];
        }

        $list = $this->call($server, 'GET', '/package');
        if (! $list['success']) {
            return ['updated' => 0, 'errors' => $services->count()];
        }

        $idByDomain = [];
        foreach (($list['raw'] ?? []) as $package) {
            if (! empty($package['name']) && ! empty($package['id'])) {
                $idByDomain[strtolower((string) $package['name'])] = (string) $package['id'];
            }
        }

        $updated = 0;
        $errors = 0;

        foreach ($services as $service) {
            $data = $this->getModuleData($service);
            $id = (string) ($data['twentyi_package_id'] ?? '');

            if ($id === '' || $id === '*') {
                $id = $idByDomain[strtolower((string) $service->domain)] ?? '';
            }

            if ($id === '') {
                // The package is gone from 20i, or was never made.
                $errors++;

                continue;
            }

            $usage = $this->call($server, 'GET', "/package/{$id}/web/usage");
            $limits = $this->call($server, 'GET', "/package/{$id}/limits");

            // A new package answers with "DiskMb": null until 20i has measured
            // it, so a null is 0 MB used, not a failed call.
            if (! $usage['success'] || ! is_array($usage['raw']) || $usage['raw'] === []) {
                $errors++;

                continue;
            }

            $u = $usage['raw'];
            $l = $limits['success'] && is_array($limits['raw']) ? $limits['raw'] : [];

            $updateData = [
                'disk_usage' => (int) round((float) ($u['DiskMb'] ?? 0)),
                'bw_usage' => (int) round(
                    (float) ($u['Bandwidth']['MbIn'] ?? 0) + (float) ($u['Bandwidth']['MbOut'] ?? 0)
                ),
            ];

            // Only touch the limits when the limits call worked.
            if ($l !== []) {
                $updateData['disk_limit'] = is_numeric($l['webspace'] ?? null) ? (int) $l['webspace'] : 0;
                $updateData['bw_limit'] = is_numeric($l['bandwidth'] ?? null) ? (int) $l['bandwidth'] : 0;
            }

            $service->update($updateData);
            $updated++;
        }

        return ['updated' => $updated, 'errors' => $errors];
    }

    /**
     * 20i package types, as the product form offers them. Virtual (VPS)
     * platforms are left out, as the WHMCS module does.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function listPackages(Server $server): array
    {
        $result = $this->call($server, 'GET', '/reseller/*/packageTypes');

        if (! $result['success'] || ! is_array($result['raw'])) {
            return [];
        }

        $out = [];

        foreach ($result['raw'] as $type) {
            if (($type['platform'] ?? null) === 'virtual' || empty($type['id'])) {
                continue;
            }

            $out[] = [
                'id' => (string) $type['id'],
                'name' => (string) ($type['label'] ?? $type['id']),
            ];
        }

        usort($out, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $out;
    }

    public function testConnection(Server $server): bool
    {
        try {
            return $this->call($server, 'GET', '/reseller/*/packageTypes')['success'];
        } catch (\Throwable $e) {
            Log::error('TwentyIModule::testConnection exception', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Live figures for the service page, in the shape AaPanelModule::liveUsage()
     * returns. 0 as a quota means unlimited.
     *
     * @return array<string, mixed>
     */
    public function liveUsage(Service $service): array
    {
        try {
            $server = $this->getServer($service);
            $id = $server ? $this->packageId($server, $service) : null;

            if (! $server || ! $id) {
                return ['available' => false];
            }

            $usage = $this->call($server, 'GET', "/package/{$id}/web/usage");
            $limits = $this->call($server, 'GET', "/package/{$id}/limits");

            // "DiskMb" is null on a package 20i has not measured yet: show 0.
            if (! $usage['success'] || ! is_array($usage['raw']) || $usage['raw'] === []) {
                return ['available' => false];
            }

            $u = $usage['raw'];
            $l = $limits['success'] && is_array($limits['raw']) ? $limits['raw'] : [];

            return [
                'available' => true,
                'disk' => [
                    'used_mb' => (int) round((float) ($u['DiskMb'] ?? 0)),
                    'quota_mb' => is_numeric($l['webspace'] ?? null) ? (int) $l['webspace'] : 0,
                ],
                'bandwidth' => [
                    'used_mb' => (int) round((float) ($u['Bandwidth']['MbIn'] ?? 0) + (float) ($u['Bandwidth']['MbOut'] ?? 0)),
                    'quota_mb' => is_numeric($l['bandwidth'] ?? null) ? (int) $l['bandwidth'] : 0,
                ],
                'cpu' => null,
                'ram' => null,
                'domains' => [],
            ];
        } catch (\Throwable) {
            return ['available' => false];
        }
    }

    // -------------------------------------------------------------------------
    // Single sign-on (replaces cPanel's password-based login)
    // -------------------------------------------------------------------------

    /**
     * "Login to panel": builds a one-time StackCP login URL for the service.
     * PNLCS asks for this by name (the AaPanel and Panelica modules do the same)
     * and redirects the customer to data['url']. Needs the auth half of the
     * combined API key.
     */
    public function ssoLogin(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->buildResult(false, 'No 20i server configured.');
        }

        [$servicesKey, $authKey] = $this->keys($server);
        if ($authKey === '') {
            return $this->buildResult(false, 'The 20i API key has no auth half (expected "general+oauth").');
        }

        try {
            $packageId = $this->packageId($server, $service);
            $package = $packageId ? $this->request('GET', self::API_URL, "/package/{$packageId}", $servicesKey) : null;

            $data = $this->getModuleData($service);
            $stackUser = (string) ($data['twentyi_stack_user'] ?? ($package['stackUsers'][0] ?? ''));

            if ($stackUser === '') {
                return $this->buildResult(false, 'No 20i stack user to sign in as.');
            }

            $token = $this->request('POST', self::AUTH_URL, '/login/authenticate', $authKey, [
                'grant_type' => 'client_credentials',
                'scope' => $stackUser,
            ]);
            $accessToken = (string) ($token['access_token'] ?? '');

            if ($accessToken === '') {
                return $this->buildResult(false, '20i did not return an access token.');
            }

            $brand = $this->request('GET', self::API_URL, '/reseller/*/customisations', $servicesKey) ?? [];
            $session = $this->request('POST', self::PANEL_URL, '/login/implicitBranded', $accessToken, ['brand' => $brand]);
            $sessionId = (string) ($session['session_id'] ?? '');

            if ($sessionId === '') {
                return $this->buildResult(false, '20i did not return a session.');
            }
        } catch (\Throwable $e) {
            return $this->buildResult(false, 'Single sign-on failed: '.$e->getMessage());
        }

        // With a white-label brand domain the login lives on the reseller's own
        // domain ("*" means the service's domain); otherwise on stackcp.com.
        $base = self::PANEL_URL;
        $brandDomain = $brand['brandDomain'] ?? null;
        if ($brandDomain) {
            $host = $brandDomain === '*' ? ($package['name'] ?? $service->domain) : $brandDomain;
            if ($host) {
                // https here; the 20i WHMCS module builds this with http://.
                $base = 'https://'.($brand['brandSubdomain'] ?? 'my').'.'.$host.'/';
            }
        }

        return $this->buildResult(true, 'OK', [
            'url' => $base.'login/sso?'.http_build_query(['PHPSESSID' => $sessionId]),
        ]);
    }

    // -------------------------------------------------------------------------

    private function productConfig(Service $service): array
    {
        $raw = $service->product->config_options ?? null;
        $config = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($config) ? $config : [];
    }
}
