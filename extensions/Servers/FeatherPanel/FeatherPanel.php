<?php

namespace Paymenter\Extensions\Servers\FeatherPanel;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Models\Product;
use App\Models\Service;
use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * FeatherPanel server extension for Paymenter.
 *
 * Provisions three kinds of products on a FeatherPanel install through its admin API:
 *  - game   : game servers on Wings nodes (realm/spell, allocations, limits, variables)
 *  - vds    : VDS / virtual machines on Proxmox VM nodes (templates, CPU/RAM/disk)
 *  - web    : web hosting WebSpaces on FeatherQuilld web nodes (webplates, hosting packages)
 *
 * Every panel resource is tagged with an external ID derived from the Paymenter service ID,
 * so all lifecycle calls are idempotent and can be retried safely.
 */
#[ExtensionMeta(
    name: 'FeatherPanel',
    description: 'Sell FeatherPanel game servers, VDS and web hosting.',
    version: '1.0.0',
    author: 'MythicalSystems',
    url: 'https://featherpanel.com',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA2NCA2NCI+PHJlY3Qgd2lkdGg9IjY0IiBoZWlnaHQ9IjY0IiByeD0iMTQiIGZpbGw9IiMxMTE4MjciLz48cGF0aCBkPSJNNDggMTJDMzAgMTQgMTggMjYgMTYgNDhjNi04IDEyLTEyIDIwLTE0LTYgMC0xMC0yLTEyLTQgOCAwIDE0LTIgMTgtOC00IDAtOC0xLTEwLTMgOCAwIDEzLTMgMTYtN3oiIGZpbGw9IiM2MzY2ZjEiLz48L3N2Zz4='
)]
class FeatherPanel extends Server
{
    public const TYPE_GAME = 'game';

    public const TYPE_VDS = 'vds';

    public const TYPE_WEB = 'web';

    /* --------------------------------------------------------------------
     | Extension / server settings
     * ------------------------------------------------------------------ */

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'host',
                'label' => 'FeatherPanel URL',
                'type' => 'text',
                'description' => 'Base URL of the panel, for example https://panel.example.com',
                'required' => true,
                'validation' => 'url',
            ],
            [
                'name' => 'api_key',
                'label' => 'Admin API key',
                'type' => 'text',
                'description' => 'Private key of an admin API client (Admin → API keys).',
                'required' => true,
                'encrypted' => true,
            ],
            [
                'name' => 'external_id_prefix',
                'label' => 'External ID prefix',
                'type' => 'text',
                'description' => 'Panel resources get the external ID <prefix><service id>. Use a different prefix per Paymenter install if several share one panel.',
                'default' => 'paymenter-',
                'required' => false,
            ],
            [
                'name' => 'sso_expires',
                'label' => 'Login link lifetime (minutes)',
                'type' => 'number',
                'default' => 5,
                'min_value' => 1,
                'max_value' => 60,
                'required' => false,
            ],
        ];
    }

    public function testConfig(): bool|string
    {
        try {
            $this->api('GET', '/api/admin/users', ['limit' => 1]);
            $this->api('GET', '/api/admin/locations', ['limit' => 1]);
        } catch (Exception $e) {
            return $e->getMessage();
        }

        return true;
    }

    /* --------------------------------------------------------------------
     | Product settings
     * ------------------------------------------------------------------ */

    public function getProductConfig($values = []): array
    {
        $type = $values['product_type'] ?? self::TYPE_GAME;

        $fields = [[
            'name' => 'product_type',
            'label' => 'Product type',
            'type' => 'select',
            'options' => [
                self::TYPE_GAME => 'Game server',
                self::TYPE_VDS => 'VDS / virtual machine',
                self::TYPE_WEB => 'Web hosting (WebSpace)',
            ],
            'default' => self::TYPE_GAME,
            'required' => true,
            'live' => true,
        ]];

        return array_merge($fields, match ($type) {
            self::TYPE_VDS => $this->vdsProductConfig($values),
            self::TYPE_WEB => $this->webProductConfig($values),
            default => $this->gameProductConfig($values),
        });
    }

    public function getCheckoutConfig($product = null, $values = [], $settings = []): array
    {
        $settings = is_array($settings) ? $settings : [];
        $type = $settings['product_type'] ?? self::TYPE_GAME;

        if ($type === self::TYPE_WEB) {
            return [[
                'name' => 'domain',
                'type' => 'text',
                'label' => 'Domain',
                'required' => true,
                'validation' => ['required', 'regex:/^(?=.{1,253}$)(?!-)([a-z0-9-]{1,63}\.)+[a-z]{2,63}$/i'],
                'placeholder' => 'example.com',
            ]];
        }
        if ($type === self::TYPE_VDS) {
            return [[
                'name' => 'hostname',
                'type' => 'text',
                'label' => 'Hostname',
                'required' => false,
                'validation' => ['nullable', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/i'],
                'placeholder' => 'vds1.example.com',
            ]];
        }

        return [];
    }

    private function gameProductConfig(array $values): array
    {
        $locations = $this->optionList('/api/admin/locations', 'locations', fn ($l) => ($l['type'] ?? 'game') === 'game');
        $nodes = $this->optionList('/api/admin/nodes', 'nodes');
        $realms = $this->optionList('/api/admin/realms', 'realms');
        $spells = [];
        if (!empty($values['realm_id'])) {
            $spells = $this->optionList('/api/admin/spells', 'spells', fn ($s) => (int) ($s['realm_id'] ?? 0) === (int) $values['realm_id'], ['realm_id' => (int) $values['realm_id']]);
        }

        return [
            ['name' => 'location_ids', 'label' => 'Location(s)', 'type' => 'select', 'options' => $locations, 'multiple' => true, 'database_type' => 'array', 'required' => false, 'description' => 'Deploy on any node in these locations (ignored when a node is set).'],
            ['name' => 'node_id', 'label' => 'Node', 'type' => 'select', 'options' => $nodes, 'required' => false, 'description' => 'Optional: always deploy on this node.'],
            ['name' => 'realm_id', 'label' => 'Realm', 'type' => 'select', 'options' => $realms, 'required' => true, 'live' => true],
            ['name' => 'spell_id', 'label' => 'Spell', 'type' => 'select', 'options' => $spells, 'required' => true],
            ['name' => 'memory', 'label' => 'Memory', 'type' => 'number', 'suffix' => 'MiB', 'required' => true, 'min_value' => 0, 'description' => '0 = unlimited'],
            ['name' => 'swap', 'label' => 'Swap', 'type' => 'number', 'suffix' => 'MiB', 'required' => true, 'default' => 0, 'min_value' => -1, 'description' => '-1 = unlimited, 0 = disabled'],
            ['name' => 'disk', 'label' => 'Disk', 'type' => 'number', 'suffix' => 'MiB', 'required' => true, 'min_value' => 0, 'description' => '0 = unlimited'],
            ['name' => 'cpu', 'label' => 'CPU limit', 'type' => 'number', 'suffix' => '%', 'required' => true, 'min_value' => 0, 'description' => '100 = one core, 0 = unlimited'],
            ['name' => 'io', 'label' => 'Block IO weight', 'type' => 'number', 'default' => 500, 'min_value' => 10, 'max_value' => 1000, 'required' => true],
            ['name' => 'threads', 'label' => 'CPU pinning', 'type' => 'text', 'required' => false, 'description' => 'Optional, e.g. 0,2-3', 'validation' => 'nullable|regex:/^[0-9]+(?:-[0-9]+)?(?:,[0-9]+(?:-[0-9]+)?)*$/'],
            ['name' => 'databases', 'label' => 'Databases', 'type' => 'number', 'default' => 0, 'min_value' => 0, 'required' => true],
            ['name' => 'backups', 'label' => 'Backups', 'type' => 'number', 'default' => 0, 'min_value' => 0, 'required' => true],
            ['name' => 'additional_allocations', 'label' => 'Additional ports', 'type' => 'number', 'default' => 0, 'min_value' => 0, 'required' => true, 'description' => 'Extra allocations assigned on top of the primary port.'],
            ['name' => 'docker_image', 'label' => 'Docker image', 'type' => 'text', 'required' => false, 'description' => 'Leave empty to use the spell default image.'],
            ['name' => 'startup', 'label' => 'Startup command', 'type' => 'text', 'required' => false, 'description' => 'Leave empty to use the spell startup command.'],
            ['name' => 'environment', 'label' => 'Variables (JSON)', 'type' => 'textarea', 'required' => false, 'validation' => 'nullable|json', 'description' => 'Spell variable values, e.g. {"MINECRAFT_VERSION":"1.21.4"}. Config options named after a variable override these.'],
            ['name' => 'skip_scripts', 'label' => 'Skip install script', 'type' => 'checkbox'],
            ['name' => 'oom_killer', 'label' => 'Enable OOM killer', 'type' => 'checkbox'],
        ];
    }

    private function vdsProductConfig(array $values): array
    {
        $vmNodes = $this->optionList('/api/admin/vm-nodes', 'vm_nodes');
        $templates = [];
        if (!empty($values['vm_node_id'])) {
            try {
                $res = $this->api('GET', '/api/admin/vm-nodes/' . (int) $values['vm_node_id'] . '/templates');
                foreach ($res['templates'] ?? [] as $t) {
                    $templates[$t['id']] = $t['name'] . ' (' . ($t['guest_type'] ?? 'qemu') . ')';
                }
            } catch (Exception $e) {
            }
        }

        return [
            ['name' => 'vm_node_id', 'label' => 'VM node', 'type' => 'select', 'options' => $vmNodes, 'required' => true, 'live' => true],
            ['name' => 'template_id', 'label' => 'Template', 'type' => 'select', 'options' => $templates, 'required' => true, 'description' => 'Default OS template. A config option named template_id lets customers pick another one.'],
            ['name' => 'memory', 'label' => 'Memory', 'type' => 'number', 'suffix' => 'MiB', 'required' => true, 'min_value' => 128, 'default' => 2048],
            ['name' => 'cpus', 'label' => 'CPU sockets', 'type' => 'number', 'required' => true, 'min_value' => 1, 'default' => 1],
            ['name' => 'cores', 'label' => 'Cores per socket', 'type' => 'number', 'required' => true, 'min_value' => 1, 'default' => 2],
            ['name' => 'disk', 'label' => 'Disk', 'type' => 'number', 'suffix' => 'GiB', 'required' => true, 'min_value' => 1, 'default' => 20],
            ['name' => 'storage', 'label' => 'Proxmox storage', 'type' => 'text', 'default' => 'local', 'required' => false],
            ['name' => 'bridge', 'label' => 'Network bridge', 'type' => 'text', 'default' => 'vmbr0', 'required' => false],
            ['name' => 'pve_node', 'label' => 'Proxmox node name', 'type' => 'text', 'required' => false, 'description' => 'Optional, for clusters.'],
            ['name' => 'backup_limit', 'label' => 'Backups', 'type' => 'number', 'default' => 2, 'min_value' => 0, 'max_value' => 100, 'required' => false],
            ['name' => 'ci_user', 'label' => 'Cloud-init user', 'type' => 'text', 'default' => 'admin', 'required' => false, 'description' => 'Login user for KVM templates. A random password is generated per VM.'],
            ['name' => 'create_wait', 'label' => 'Wait for creation (seconds)', 'type' => 'number', 'default' => 20, 'min_value' => 0, 'max_value' => 120, 'required' => false, 'description' => 'How long to wait for the VM to come up before returning. Creation continues in the panel either way.'],
        ];
    }

    private function webProductConfig(array $values): array
    {
        $webNodes = $this->optionList('/api/admin/web-nodes', 'web_nodes');
        $webplates = $this->optionList('/api/admin/webplates', 'webplates');
        $packages = ['' => 'None (use the limits below)'] + $this->optionList('/api/admin/hosting-packages', 'packages');

        return [
            ['name' => 'web_node_id', 'label' => 'Web node', 'type' => 'select', 'options' => $webNodes, 'required' => true],
            ['name' => 'webplate_id', 'label' => 'WebPlate', 'type' => 'select', 'options' => $webplates, 'required' => true],
            ['name' => 'hosting_package_id', 'label' => 'Hosting package', 'type' => 'select', 'options' => $packages, 'required' => false, 'description' => 'When set, the package limits are used.'],
            ['name' => 'disk', 'label' => 'Disk', 'type' => 'number', 'suffix' => 'MiB', 'default' => 1024, 'min_value' => 1, 'required' => false],
            ['name' => 'cpu_limit', 'label' => 'CPU limit (cores)', 'type' => 'number', 'default' => 0, 'min_value' => 0, 'required' => false, 'description' => '0 = unlimited'],
            ['name' => 'memory_limit', 'label' => 'Memory limit', 'type' => 'number', 'suffix' => 'MiB', 'default' => 0, 'min_value' => 0, 'required' => false, 'description' => '0 = unlimited'],
            ['name' => 'bandwidth_limit_gb', 'label' => 'Monthly bandwidth', 'type' => 'number', 'suffix' => 'GB', 'required' => false, 'description' => 'Empty = unlimited'],
            ['name' => 'database_limit', 'label' => 'Databases', 'type' => 'number', 'default' => 1, 'min_value' => 0, 'required' => false],
            ['name' => 'mailbox_limit', 'label' => 'Mailboxes', 'type' => 'number', 'default' => 0, 'min_value' => 0, 'required' => false],
            ['name' => 'ssl', 'label' => 'Enable SSL (ACME)', 'type' => 'checkbox'],
        ];
    }

    /* --------------------------------------------------------------------
     | Lifecycle
     * ------------------------------------------------------------------ */

    public function createServer(Service $service, $settings, $properties)
    {
        $settings = $this->merge($settings, $properties);
        $user = $this->ensureUser($service);

        return match ($this->type($settings)) {
            self::TYPE_VDS => $this->createVds($service, $settings, $user),
            self::TYPE_WEB => $this->createWeb($service, $settings, $user),
            default => $this->createGame($service, $settings, $user),
        };
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->requireResource($service, $settings);
        $this->api('POST', $ref['base'] . '/suspend', [
            'reason_category' => 'payment_overdue',
            'reason_details' => 'Suspended by Paymenter (service #' . $service->id . ')',
            'reason' => 'Payment overdue: suspended by Paymenter (service #' . $service->id . ')',
        ]);

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->requireResource($service, $settings);
        $this->api('POST', $ref['base'] . '/unsuspend');

        return true;
    }

    public function terminateServer(Service $service, $settings, $properties)
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->findResource($service, $settings);
        if ($ref === null) {
            // Already gone: terminating twice is fine.
            return true;
        }
        if (!empty($ref['pending'])) {
            throw new Exception('The VDS is still being created on the panel (creation ' . $ref['creation_id'] . '); try again in a minute.');
        }
        $this->api('DELETE', $ref['base'], [], [404]);

        return true;
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->requireResource($service, $settings);

        switch ($this->type($settings)) {
            case self::TYPE_VDS:
                $this->upgradeVds($ref, $settings);
                break;
            case self::TYPE_WEB:
                $this->api('PATCH', $ref['base'], $this->webLimits($settings));
                break;
            default:
                $this->api('PATCH', $ref['base'], $this->gameLimits($settings) + [
                    'allocation_limit' => 1 + (int) ($settings['additional_allocations'] ?? 0),
                ]);
                $this->topUpAllocations($ref['resource'], (int) ($settings['additional_allocations'] ?? 0));
        }

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->findResource($service, $settings);
        if ($ref === null) {
            return [];
        }
        if (!empty($ref['pending'])) {
            return [['type' => 'text', 'label' => 'Status', 'text' => 'Being created…']];
        }

        $r = $ref['resource'];
        $actions = [[
            'type' => 'button',
            'label' => 'Open in FeatherPanel',
            'function' => 'ssoLink',
        ]];
        $status = match ($this->type($settings)) {
            self::TYPE_GAME => !empty($r['suspended']) ? 'suspended' : ($r['status'] ?? 'unknown'),
            default => $r['status'] ?? 'unknown',
        };
        $actions[] = ['type' => 'text', 'label' => 'Status', 'text' => (string) $status];
        $address = $this->addressOf($this->type($settings), $r);
        if ($address !== null) {
            $actions[] = ['type' => 'text', 'label' => 'Address', 'text' => $address];
        }

        return $actions;
    }

    /**
     * Button action: one-time login link for the service owner that lands on the resource.
     */
    public function ssoLink(Service $service, $settings = [], $properties = []): string
    {
        $settings = $this->merge($settings, $properties);
        $ref = $this->requireResource($service, $settings);
        $user = $this->findUserByEmail($service->user->email);
        if ($user === null) {
            throw new Exception('Panel account not found for this service.');
        }
        $minutes = max(1, min(60, (int) ($this->config('sso_expires') ?: 5)));
        $token = $this->api('POST', '/api/admin/users/' . $user['uuid'] . '/sso-token', ['expires_in' => $minutes])['token'] ?? null;
        if (!$token) {
            throw new Exception('The panel did not return a login token.');
        }

        return $this->host() . '/auth/login?sso_token=' . rawurlencode($token) . '&redirect=' . rawurlencode($ref['path']);
    }

    /* --------------------------------------------------------------------
     | Game servers
     * ------------------------------------------------------------------ */

    private function createGame(Service $service, array $settings, array $user): array
    {
        $externalId = $this->externalId($service);
        $existing = $this->findGame($externalId);
        if ($existing) {
            return $this->gameResult($existing);
        }

        $spellId = (int) ($settings['spell_id'] ?? 0);
        $realmId = (int) ($settings['realm_id'] ?? 0);
        if ($spellId <= 0 || $realmId <= 0) {
            throw new Exception('Product is missing realm_id / spell_id.');
        }
        $spell = $this->api('GET', '/api/admin/spells/' . $spellId)['spell'] ?? null;
        if (!$spell) {
            throw new Exception('Spell ' . $spellId . ' not found on the panel.');
        }
        $variables = $this->api('GET', '/api/admin/spells/' . $spellId . '/variables')['variables'] ?? [];

        $env = [];
        $productEnv = [];
        if (!empty($settings['environment'])) {
            $decoded = json_decode((string) $settings['environment'], true);
            if (is_array($decoded)) {
                $productEnv = $decoded;
            }
        }
        foreach ($variables as $var) {
            $key = $var['env_variable'];
            $value = $settings[$key] ?? $productEnv[$key] ?? $var['default_value'] ?? '';
            $env[$key] = (string) $value;
        }

        $extra = max(0, (int) ($settings['additional_allocations'] ?? 0));
        [$nodeId, $allocations] = $this->pickNodeAndAllocations($settings, 1 + $extra);

        $image = trim((string) ($settings['docker_image'] ?? ''));
        if ($image === '') {
            $image = (string) ($spell['default_docker_image'] ?? '');
            if ($image === '') {
                $images = json_decode((string) ($spell['docker_images'] ?? ''), true);
                $image = is_array($images) && $images ? (string) reset($images) : '';
            }
        }
        $startup = trim((string) ($settings['startup'] ?? '')) ?: (string) ($spell['startup'] ?? '');

        $body = [
            'external_id' => $externalId,
            'name' => $this->resourceName($service, $settings),
            'description' => 'Paymenter service #' . $service->id,
            'owner_id' => (int) $user['id'],
            'node_id' => $nodeId,
            'allocation_id' => (int) $allocations[0]['id'],
            'realms_id' => $realmId,
            'spell_id' => $spellId,
            'image' => $image,
            'startup' => $startup,
            'variables' => $env,
            'skip_scripts' => $this->truthy($settings['skip_scripts'] ?? false) ? 1 : 0,
            'oom_killer' => $this->truthy($settings['oom_killer'] ?? false),
            'allocation_limit' => 1 + $extra,
        ] + $this->gameLimits($settings);

        try {
            $created = $this->api('PUT', '/api/admin/servers', $body);
        } catch (Exception $e) {
            // Another worker may have created it in the meantime.
            if ($existing = $this->findGame($externalId)) {
                return $this->gameResult($existing);
            }
            throw $e;
        }
        $serverId = (int) ($created['server_id'] ?? $created['server']['id'] ?? 0);
        foreach (array_slice($allocations, 1) as $alloc) {
            $this->api('POST', '/api/admin/servers/' . $serverId . '/allocations', ['allocation_id' => (int) $alloc['id']]);
        }

        $server = $this->findGame($externalId) ?? ['id' => $serverId];

        return $this->gameResult($server);
    }

    private function gameLimits(array $settings): array
    {
        $out = [
            'memory' => (int) ($settings['memory'] ?? 0),
            'swap' => (int) ($settings['swap'] ?? 0),
            'disk' => (int) ($settings['disk'] ?? 0),
            'io' => (int) ($settings['io'] ?? 500) ?: 500,
            'cpu' => (int) ($settings['cpu'] ?? 0),
            'database_limit' => (int) ($settings['databases'] ?? 0),
            'backup_limit' => (int) ($settings['backups'] ?? 0),
        ];
        $threads = trim((string) ($settings['threads'] ?? ''));
        $out['threads'] = $threads === '' ? null : $threads;

        return $out;
    }

    /**
     * @return array{0:int,1:array<int,array>}
     */
    private function pickNodeAndAllocations(array $settings, int $needed): array
    {
        $candidates = [];
        if (!empty($settings['node_id'])) {
            $candidates[] = (int) $settings['node_id'];
        } else {
            $locationIds = $settings['location_ids'] ?? [];
            if (is_string($locationIds)) {
                $decoded = json_decode($locationIds, true);
                $locationIds = is_array($decoded) ? $decoded : array_filter(explode(',', $locationIds));
            }
            if (!empty($settings['location_id'])) {
                $locationIds = [$settings['location_id']];
            }
            $locationIds = array_map('intval', (array) $locationIds);
            foreach ($this->listAll('/api/admin/nodes', 'nodes') as $node) {
                if (!empty($node['maintenance_mode'])) {
                    continue;
                }
                if ($locationIds && !in_array((int) $node['location_id'], $locationIds, true)) {
                    continue;
                }
                $candidates[] = (int) $node['id'];
            }
        }
        foreach ($candidates as $nodeId) {
            $free = $this->api('GET', '/api/admin/allocations', ['node_id' => $nodeId, 'not_used' => 'true', 'limit' => max(10, $needed)])['allocations'] ?? [];
            $free = array_values(array_filter($free, fn ($a) => empty($a['server_id'])));
            if (count($free) >= $needed) {
                return [$nodeId, array_slice($free, 0, $needed)];
            }
        }

        throw new Exception('No node has ' . $needed . ' free allocation(s) for this product.');
    }

    private function topUpAllocations(array $server, int $extra): void
    {
        $assigned = $this->api('GET', '/api/admin/servers/' . (int) $server['id'] . '/allocations')['allocations'] ?? null;
        if (!is_array($assigned)) {
            return;
        }
        $missing = (1 + $extra) - count($assigned);
        if ($missing <= 0) {
            return;
        }
        $free = $this->api('GET', '/api/admin/allocations', ['node_id' => (int) $server['node_id'], 'not_used' => 'true', 'limit' => max(10, $missing)])['allocations'] ?? [];
        foreach (array_slice(array_values(array_filter($free, fn ($a) => empty($a['server_id']))), 0, $missing) as $alloc) {
            $this->api('POST', '/api/admin/servers/' . (int) $server['id'] . '/allocations', ['allocation_id' => (int) $alloc['id']]);
        }
    }

    private function findGame(string $externalId): ?array
    {
        $res = $this->api('GET', '/api/admin/servers/external/' . rawurlencode($externalId), [], [404]);

        return $res === null ? null : ($res['server'] ?? $res);
    }

    private function gameResult(array $server): array
    {
        return [
            'server' => $server['id'] ?? null,
            'uuid' => $server['uuid'] ?? null,
            'link' => isset($server['uuidShort']) ? $this->host() . '/server/' . $server['uuidShort'] : $this->host(),
        ];
    }

    /* --------------------------------------------------------------------
     | VDS
     * ------------------------------------------------------------------ */

    private function createVds(Service $service, array $settings, array $user): array
    {
        $externalId = $this->externalId($service);
        $existing = $this->findVds($externalId);
        if ($existing !== null) {
            return $this->vdsResult($existing, null);
        }

        $ciPassword = Str::password(20, symbols: false);
        $body = [
            'external_id' => $externalId,
            'user_uuid' => $user['uuid'],
            'vm_node_id' => (int) ($settings['vm_node_id'] ?? 0),
            'template_id' => (int) ($settings['template_id'] ?? 0),
            'memory' => (int) ($settings['memory'] ?? 2048),
            'cpus' => max(1, (int) ($settings['cpus'] ?? 1)),
            'cores' => max(1, (int) ($settings['cores'] ?? 1)),
            'disk' => max(1, (int) ($settings['disk'] ?? 20)),
            'hostname' => $this->vdsHostname($service, $settings),
            'ci_user' => trim((string) ($settings['ci_user'] ?? '')) ?: 'admin',
            'ci_password' => $ciPassword,
            'notes' => 'Paymenter service #' . $service->id,
            'on_boot' => 1,
        ];
        foreach (['storage', 'bridge', 'pve_node'] as $key) {
            if (!empty($settings[$key])) {
                $body[$key] = (string) $settings[$key];
            }
        }
        if (isset($settings['backup_limit']) && $settings['backup_limit'] !== '') {
            $body['backup_limit'] = (int) $settings['backup_limit'];
        }
        if ($body['vm_node_id'] <= 0 || $body['template_id'] <= 0) {
            throw new Exception('Product is missing vm_node_id / template_id.');
        }

        try {
            $res = $this->api('PUT', '/api/admin/vm-instances', $body);
            $creationId = (string) ($res['creation_id'] ?? '');
        } catch (FeatherPanelApiException $e) {
            if ($e->status === 409) {
                return $this->vdsResult($this->findVds($externalId) ?? ['pending' => true, 'creation_id' => $e->data['creation_id'] ?? null], null);
            }
            throw $e;
        }

        $wait = (int) ($settings['create_wait'] ?? 20);
        $deadline = time() + max(0, min(120, $wait));
        $status = ['status' => 'pending'];
        while ($creationId !== '' && time() < $deadline) {
            $status = $this->api('GET', '/api/admin/vm-instances/creation-status/' . rawurlencode($creationId), [], [404]) ?? ['status' => 'unknown'];
            if (in_array($status['status'] ?? '', ['active', 'failed'], true)) {
                break;
            }
            sleep(2);
        }
        if (($status['status'] ?? '') === 'failed') {
            throw new Exception('VDS creation failed on the panel: ' . ($status['error'] ?? 'unknown error'));
        }
        if (($status['status'] ?? '') === 'active' && !empty($status['instance'])) {
            return $this->vdsResult($status['instance'], ['user' => $status['ci_user'] ?? $body['ci_user'], 'password' => $ciPassword]);
        }

        return $this->vdsResult(['pending' => true, 'creation_id' => $creationId], ['user' => $body['ci_user'], 'password' => $ciPassword]);
    }

    private function upgradeVds(array $ref, array $settings): void
    {
        $vm = $ref['resource'];
        $patch = [];
        foreach (['memory', 'cpus', 'cores'] as $key) {
            if (isset($settings[$key]) && $settings[$key] !== '' && (int) $settings[$key] !== (int) ($vm[$key] ?? 0)) {
                $patch[$key] = (int) $settings[$key];
            }
        }
        if ($patch) {
            $this->api('PATCH', $ref['base'], $patch);
        }
        $newDisk = (int) ($settings['disk'] ?? 0);
        $curDisk = (int) ($vm['disk_gb'] ?? 0);
        if ($newDisk > 0 && $newDisk > $curDisk) {
            $diskKey = ($vm['vm_type'] ?? 'qemu') === 'lxc' ? 'rootfs' : 'scsi0';
            $this->api('POST', $ref['base'] . '/resize-disk', ['disk' => $diskKey, 'size' => $newDisk . 'G']);
        }
    }

    /**
     * @return array|null instance row, ['pending'=>true,'creation_id'=>..] while creating, or null
     */
    private function findVds(string $externalId): ?array
    {
        try {
            $res = $this->api('GET', '/api/admin/vm-instances/external/' . rawurlencode($externalId));
        } catch (FeatherPanelApiException $e) {
            if ($e->status === 404) {
                if (!empty($e->data['creation_id'])) {
                    return ['pending' => true, 'creation_id' => (string) $e->data['creation_id']];
                }

                return null;
            }
            throw $e;
        }

        return $res['instance'] ?? $res;
    }

    private function vdsResult(array $vm, ?array $credentials): array
    {
        $out = [
            'server' => $vm['id'] ?? null,
            'link' => isset($vm['id']) ? $this->host() . '/vds/' . $vm['id'] : $this->host(),
        ];
        if (!empty($vm['pending'])) {
            $out['status'] = 'creating';
            $out['creation_id'] = $vm['creation_id'] ?? null;
        }
        if (!empty($vm['ip_address'])) {
            $out['ip'] = $vm['ip_address'];
        }
        if ($credentials) {
            $out['username'] = $credentials['user'];
            $out['password'] = $credentials['password'];
        }

        return $out;
    }

    private function vdsHostname(Service $service, array $settings): string
    {
        $raw = strtolower(trim((string) ($settings['hostname'] ?? '')));
        if ($raw !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $raw)) {
            return $raw;
        }

        return 'vds-' . $service->id;
    }

    /* --------------------------------------------------------------------
     | Web hosting
     * ------------------------------------------------------------------ */

    private function createWeb(Service $service, array $settings, array $user): array
    {
        $externalId = $this->externalId($service);
        if ($existing = $this->findWeb($externalId)) {
            return $this->webResult($existing);
        }
        $domain = strtolower(trim((string) ($settings['domain'] ?? '')));
        $body = [
            'external_id' => $externalId,
            'name' => $domain !== '' ? $domain : $this->resourceName($service, $settings),
            'description' => 'Paymenter service #' . $service->id,
            'web_node_id' => (int) ($settings['web_node_id'] ?? 0),
            'webplate_id' => (int) ($settings['webplate_id'] ?? 0),
            'owner_id' => (int) $user['id'],
            'domains' => $domain !== '' ? [$domain] : [],
            'ssl' => $this->truthy($settings['ssl'] ?? false),
            'start_on_completion' => true,
        ] + $this->webLimits($settings);
        if (!empty($settings['hosting_package_id'])) {
            $body['hosting_package_id'] = (int) $settings['hosting_package_id'];
        }
        if ($body['web_node_id'] <= 0 || $body['webplate_id'] <= 0) {
            throw new Exception('Product is missing web_node_id / webplate_id.');
        }

        try {
            $res = $this->api('PUT', '/api/admin/webspaces', $body);
        } catch (FeatherPanelApiException $e) {
            if ($e->status === 409 && ($existing = $this->findWeb($externalId))) {
                return $this->webResult($existing);
            }
            throw $e;
        }

        return $this->webResult($res['webspace'] ?? []);
    }

    private function webLimits(array $settings): array
    {
        $limits = [];
        $package = null;
        if (!empty($settings['hosting_package_id'])) {
            $package = $this->api('GET', '/api/admin/hosting-packages/' . (int) $settings['hosting_package_id'], [], [404]);
            $package = $package['package'] ?? $package;
        }
        $src = is_array($package) && $package ? $package : $settings;
        foreach (['disk' => 'int', 'cpu_limit' => 'float', 'memory_limit' => 'int', 'database_limit' => 'int', 'mailbox_limit' => 'int'] as $key => $cast) {
            if (isset($src[$key]) && $src[$key] !== '') {
                $limits[$key] = $cast === 'float' ? (float) $src[$key] : (int) $src[$key];
            }
        }
        if (array_key_exists('bandwidth_limit_gb', $src)) {
            $limits['bandwidth_limit_gb'] = ($src['bandwidth_limit_gb'] === null || $src['bandwidth_limit_gb'] === '') ? null : (int) $src['bandwidth_limit_gb'];
        }

        return $limits;
    }

    private function findWeb(string $externalId): ?array
    {
        $res = $this->api('GET', '/api/admin/webspaces/external/' . rawurlencode($externalId), [], [404]);

        return $res === null ? null : ($res['webspace'] ?? $res);
    }

    private function webResult(array $space): array
    {
        return [
            'server' => $space['uuid'] ?? null,
            'domain' => $space['domains'][0] ?? null,
            'link' => isset($space['uuidShort']) ? $this->host() . '/webspace/' . $space['uuidShort'] : $this->host(),
        ];
    }

    /* --------------------------------------------------------------------
     | Shared helpers
     * ------------------------------------------------------------------ */

    /**
     * Find the panel resource for a service.
     *
     * @return array{resource:array,base:string,path:string,pending?:bool,creation_id?:string}|null
     */
    private function findResource(Service $service, array $settings): ?array
    {
        $externalId = $this->externalId($service);
        switch ($this->type($settings)) {
            case self::TYPE_VDS:
                $vm = $this->findVds($externalId);
                if ($vm === null) {
                    return null;
                }
                if (!empty($vm['pending'])) {
                    return ['resource' => $vm, 'base' => '', 'path' => '/', 'pending' => true, 'creation_id' => $vm['creation_id']];
                }

                return ['resource' => $vm, 'base' => '/api/admin/vm-instances/' . (int) $vm['id'], 'path' => '/vds/' . (int) $vm['id']];
            case self::TYPE_WEB:
                $space = $this->findWeb($externalId);

                return $space === null ? null : ['resource' => $space, 'base' => '/api/admin/webspaces/' . $space['uuid'], 'path' => '/webspace/' . ($space['uuidShort'] ?? substr(str_replace('-', '', $space['uuid']), 0, 8))];
            default:
                $server = $this->findGame($externalId);

                return $server === null ? null : ['resource' => $server, 'base' => '/api/admin/servers/' . (int) $server['id'], 'path' => '/server/' . $server['uuidShort']];
        }
    }

    private function requireResource(Service $service, array $settings): array
    {
        $ref = $this->findResource($service, $settings);
        if ($ref === null) {
            throw new Exception('Service not found on the panel (external ID ' . $this->externalId($service) . ')');
        }
        if (!empty($ref['pending'])) {
            throw new Exception('The VDS is still being created on the panel; try again in a minute.');
        }

        return $ref;
    }

    private function addressOf(string $type, array $r): ?string
    {
        if ($type === self::TYPE_VDS) {
            return $r['ip_address'] ?? null;
        }
        if ($type === self::TYPE_WEB) {
            return isset($r['domains'][0]) ? (string) $r['domains'][0] : null;
        }
        $alloc = $r['allocation'] ?? null;
        if (is_array($alloc) && isset($alloc['ip'], $alloc['port'])) {
            return ($alloc['ip_alias'] ?? null ?: $alloc['ip']) . ':' . $alloc['port'];
        }
        if (!empty($r['allocation_id'])) {
            try {
                $a = $this->api('GET', '/api/admin/allocations/' . (int) $r['allocation_id']);
                $a = $a['allocation'] ?? $a;
                if (isset($a['ip'], $a['port'])) {
                    return ($a['ip_alias'] ?? null ?: $a['ip']) . ':' . $a['port'];
                }
            } catch (Exception $e) {
            }
        }

        return null;
    }

    /**
     * Find the panel user by email or create one for the Paymenter customer.
     *
     * @return array{id:int,uuid:string}
     */
    private function ensureUser(Service $service): array
    {
        $customer = $service->user;
        if ($found = $this->findUserByEmail($customer->email)) {
            return $found;
        }

        $base = preg_replace('/[^a-zA-Z0-9_]/', '', Str::ascii((string) ($customer->name ?? ''))) ?: 'user';
        $base = substr(strtolower($base), 0, 24);
        $lastError = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $username = $base . '_' . Str::lower(Str::random(5));
            try {
                $res = $this->api('PUT', '/api/admin/users', [
                    'username' => $username,
                    'email' => $customer->email,
                    'first_name' => Str::limit(trim((string) ($customer->first_name ?? '')) ?: 'Customer', 60, ''),
                    'last_name' => Str::limit(trim((string) ($customer->last_name ?? '')) ?: (string) $customer->id, 60, ''),
                    'password' => Str::password(24),
                ]);

                return ['id' => (int) $res['user_id'], 'uuid' => (string) $res['uuid']];
            } catch (FeatherPanelApiException $e) {
                $lastError = $e;
                if ($e->errorCode === 'EMAIL_ALREADY_EXISTS' && ($found = $this->findUserByEmail($customer->email))) {
                    return $found;
                }
                if ($e->errorCode !== 'USERNAME_ALREADY_EXISTS') {
                    throw $e;
                }
            }
        }

        throw $lastError ?? new Exception('Could not create a panel user.');
    }

    private function findUserByEmail(string $email): ?array
    {
        $res = $this->api('GET', '/api/admin/users', ['search' => $email, 'limit' => 100]);
        foreach ($res['users'] ?? [] as $u) {
            if (isset($u['email']) && strcasecmp((string) $u['email'], $email) === 0) {
                return ['id' => (int) $u['id'], 'uuid' => (string) $u['uuid']];
            }
        }

        return null;
    }

    private function optionList(string $path, string $key, ?callable $filter = null, array $query = []): array
    {
        $out = [];
        try {
            foreach ($this->listAll($path, $key, $query) as $row) {
                if ($filter && !$filter($row)) {
                    continue;
                }
                $out[$row['id']] = (string) ($row['name'] ?? ('#' . $row['id']));
            }
        } catch (Exception $e) {
            // Config page must still load when the panel is unreachable.
        }

        return $out;
    }

    private function listAll(string $path, string $key, array $query = []): array
    {
        $rows = [];
        $page = 1;
        do {
            $res = $this->api('GET', $path, $query + ['page' => $page, 'limit' => 100]);
            $rows = array_merge($rows, $res[$key] ?? []);
            $hasNext = (bool) ($res['pagination']['has_next'] ?? false);
            $page++;
        } while ($hasNext && $page <= 50);

        return $rows;
    }

    private function merge($settings, $properties): array
    {
        return array_merge(is_array($settings) ? $settings : [], is_array($properties) ? $properties : []);
    }

    private function type(array $settings): string
    {
        $t = (string) ($settings['product_type'] ?? self::TYPE_GAME);

        return in_array($t, [self::TYPE_GAME, self::TYPE_VDS, self::TYPE_WEB], true) ? $t : self::TYPE_GAME;
    }

    public function externalId(Service $service): string
    {
        $prefix = $this->config('external_id_prefix');
        $prefix = is_string($prefix) && $prefix !== '' ? $prefix : 'paymenter-';

        return $prefix . $service->id;
    }

    private function resourceName(Service $service, array $settings): string
    {
        $name = trim((string) ($settings['servername'] ?? '')) ?: (($service->product->name ?? 'Service') . ' #' . $service->id);

        return Str::limit($name, 180, '');
    }

    private function truthy($v): bool
    {
        return in_array(strtolower((string) $v), ['1', 'true', 'on', 'yes'], true) || $v === true;
    }

    private function host(): string
    {
        return rtrim((string) $this->config('host'), '/');
    }

    /**
     * Call the FeatherPanel admin API and return the `data` part of the envelope.
     *
     * @param  int[]  $nullOn  HTTP statuses that return null instead of throwing
     */
    public function api(string $method, string $path, array $data = [], array $nullOn = []): ?array
    {
        $method = strtoupper($method);
        $request = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->config('api_key'),
            'Accept' => 'application/json',
            'User-Agent' => 'Paymenter-FeatherPanel/1.0',
        ])->timeout(30)->connectTimeout(10);

        $url = $this->host() . $path;
        /** @var Response $response */
        $response = match ($method) {
            'GET' => $request->get($url, $data),
            'DELETE' => $data ? $request->delete($url, $data) : $request->delete($url),
            default => $request->asJson()->send($method, $url, ['json' => (object) $data]),
        };

        if (in_array($response->status(), $nullOn, true)) {
            return null;
        }
        $json = $response->json();
        if (!$response->successful() || (is_array($json) && ($json['success'] ?? true) === false)) {
            $message = is_array($json) ? ($json['error_message'] ?? $json['message'] ?? null) : null;
            throw new FeatherPanelApiException(
                'FeatherPanel API ' . $method . ' ' . $path . ' failed (' . $response->status() . '): ' . ($message ?: Str::limit($response->body(), 200)),
                $response->status(),
                is_array($json) ? (string) ($json['error_code'] ?? '') : '',
                is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [],
            );
        }

        return is_array($json) ? (is_array($json['data'] ?? null) ? $json['data'] : []) : [];
    }
}
