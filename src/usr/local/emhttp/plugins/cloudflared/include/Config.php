<?php
namespace Cloudflared;

class Config {
    private static $instance = null;
    private $config = [];
    private $configFile;

    private const ALLOWED_KEYS = [
        'SERVICE',
        'TUNNEL_TOKEN',
        'TUNNEL_RETRIES',
        'TUNNEL_REGION',
        'TUNNEL_TRANSPORT_PROTOCOL',
        'TUNNEL_EDGE_BIND_ADDRESS',
        'TUNNEL_EDGE_IP_VERSION',
        'TUNNEL_GRACE_PERIOD',
        'TUNNEL_METRICS_ENABLED',
        'TUNNEL_METRICS',
        'TUNNEL_METRICS_CONFLICT',
        'TUNNEL_LOGLEVEL',
        'TUNNEL_ORIGIN_CERT',
        'TUNNEL_REPLICA_HOSTNAME',
        'AUTO_UPDATE',
        'AUTO_UPDATE_SCHEDULE',
        'AUTO_UPDATE_NOTIFY',
    ];

    private function __construct() {
        $this->configFile = "/boot/config/plugins/cloudflared/config/cloudflared.cfg";
        $this->loadDefaults();
        $this->loadConfig();
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function loadDefaults() {
        $this->config = [
            'SERVICE' => 'disabled',
            'TUNNEL_TOKEN' => '',
            'TUNNEL_RETRIES' => '5',
            'TUNNEL_REGION' => '',
            'TUNNEL_TRANSPORT_PROTOCOL' => 'auto',
            'TUNNEL_EDGE_BIND_ADDRESS' => '',
            'TUNNEL_EDGE_IP_VERSION' => 'auto',
            'TUNNEL_GRACE_PERIOD' => '30s',
            'TUNNEL_METRICS_ENABLED' => 'disabled',
            'TUNNEL_METRICS' => '0.0.0.0:46495',
            'TUNNEL_METRICS_CONFLICT' => 'disable_temp',
            'TUNNEL_LOGLEVEL' => 'info',
            'TUNNEL_ORIGIN_CERT' => '',
            'TUNNEL_REPLICA_HOSTNAME' => '',
            'AUTO_UPDATE' => 'enabled',
            'AUTO_UPDATE_SCHEDULE' => 'daily',
            'AUTO_UPDATE_NOTIFY' => 'enabled',
        ];
    }

    private function loadConfig() {
        if (file_exists($this->configFile)) {
            $loadedConfig = @parse_ini_file($this->configFile, false, INI_SCANNER_RAW);
            if (is_array($loadedConfig)) {
                foreach ($loadedConfig as $key => $value) {
                    if (in_array($key, self::ALLOWED_KEYS, true)) {
                        $this->config[$key] = trim((string)$value, "\"'");
                    }
                }
            }
        }
    }

    public function get($key, $default = null) {
        return $this->config[$key] ?? $default;
    }

    public function set($key, $value) {
        if (!in_array($key, self::ALLOWED_KEYS, true)) {
            return;
        }
        // Strip CR/LF and null bytes to prevent config injection
        $clean = str_replace(["\r", "\n", "\0"], '', trim((string)$value));
        // If user pasted the full Cloudflare install command instead of just the token, extract the token
        if ($key === 'TUNNEL_TOKEN' && preg_match('/(?:service\s+install|--token)\s+([^\s"\']+)/i', $clean, $m)) {
            $clean = $m[1];
        }
        $this->config[$key] = $clean;
    }

    public function save() {
        $dir = dirname($this->configFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $content = "# Cloudflared configuration\n";
        foreach (self::ALLOWED_KEYS as $key) {
            $value = $this->config[$key] ?? '';
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
            $content .= "{$key}=\"{$escaped}\"\n";
        }

        $result = @file_put_contents($this->configFile, $content, LOCK_EX);
        if ($result !== false) {
            @chmod($this->configFile, 0600);
            return true;
        }
        return false;
    }

    public function getAll() {
        return $this->config;
    }

    public function getAutoUpdateFields() {
        return [
            [
                'name' => 'AUTO_UPDATE',
                'label' => 'Auto-Update Binary',
                'type' => 'select',
                'options' => [
                    'enabled' => 'Enabled (Recommended)',
                    'disabled' => 'Disabled',
                ],
                'help' => 'Automatically check for and install SHA256-verified cloudflared security updates, persisted to USB flash with automatic rollback on failure.',
            ],
            [
                'name' => 'AUTO_UPDATE_SCHEDULE',
                'label' => 'Update Check Schedule',
                'type' => 'select',
                'options' => [
                    '6h' => 'Every 6 Hours',
                    'daily' => 'Daily (3:15 AM)',
                    'weekly' => 'Weekly (Sunday 3:15 AM)',
                ],
                'help' => 'How often Unraid checks GitHub Releases for new cloudflared versions.',
            ],
            [
                'name' => 'AUTO_UPDATE_NOTIFY',
                'label' => 'Update Notifications',
                'type' => 'select',
                'options' => [
                    'enabled' => 'Enabled',
                    'disabled' => 'Disabled',
                ],
                'help' => 'Send Unraid WebGUI notifications when cloudflared is updated or if an update fails.',
            ],
        ];
    }

    public function getBasicSettingsFields() {
        return [
            [
                'name' => 'TUNNEL_TOKEN',
                'label' => 'Tunnel Token',
                'type' => 'password',
                'help' => 'Required for tunnel authentication. Get this from your Cloudflare Zero Trust dashboard (passed securely via environment variable).',
                'placeholder' => 'Your Cloudflare tunnel token',
            ],
            [
                'name' => 'TUNNEL_REPLICA_HOSTNAME',
                'label' => 'Replica Hostname',
                'type' => 'text',
                'help' => 'Optional. Custom hostname shown in Cloudflare Zero Trust (Tunnels → Replicas). Use a single word or hyphen-separated words (e.g. tower or tower-backup) — no spaces. Does not change your Unraid server hostname.',
                'placeholder' => 'e.g. tower or tower-backup',
            ],
            [
                'name' => 'TUNNEL_METRICS_ENABLED',
                'label' => 'Expose Prometheus Metrics',
                'type' => 'select',
                'options' => [
                    'disabled' => 'Off (Recommended — avoids port clashes)',
                    'enabled' => 'On (Expose on chosen port)',
                ],
                'help' => 'Off keeps cloudflared\'s internal listener loopback-only so it cannot clash with the Unraid WebGUI or host-network Docker apps. Turn On only if you scrape Prometheus metrics.',
            ],
            [
                'name' => 'TUNNEL_METRICS',
                'label' => 'Metrics Endpoint',
                'type' => 'text',
                'help' => 'Address and port to expose Prometheus metrics on (e.g. 0.0.0.0:46495). Choose a port not used by Unraid or Docker.',
                'placeholder' => '0.0.0.0:46495',
            ],
            [
                'name' => 'TUNNEL_METRICS_CONFLICT',
                'label' => 'If Metrics Port Is In Use',
                'type' => 'select',
                'options' => [
                    'disable_temp' => 'Temporarily turn off metrics (Recommended — safest for boot)',
                    'random_port' => 'Choose a random free port',
                    'fail' => 'Fail to start',
                ],
                'help' => 'What to do if your chosen metrics port is already taken by another service on boot or restart.',
            ],
        ];
    }

    public function getAdvancedSettingsFields() {
        return [
            [
                'name' => 'TUNNEL_RETRIES',
                'label' => 'Retry Count',
                'type' => 'number',
                'help' => 'Number of connection retry attempts.',
                'min' => '1',
                'max' => '20',
            ],
            [
                'name' => 'TUNNEL_REGION',
                'label' => 'Region',
                'type' => 'select',
                'options' => ['' => 'Global (Default)', 'us' => 'United States'],
                'help' => 'Region to connect to. Leave on Global unless you specifically require US-only routing.',
            ],
            [
                'name' => 'TUNNEL_TRANSPORT_PROTOCOL',
                'label' => 'Transport Protocol',
                'type' => 'select',
                'options' => ['auto' => 'Auto', 'quic' => 'QUIC', 'http2' => 'HTTP/2'],
                'help' => 'Protocol used to connect to the Cloudflare edge.',
            ],
            [
                'name' => 'TUNNEL_EDGE_IP_VERSION',
                'label' => 'Edge IP Version',
                'type' => 'select',
                'options' => ['auto' => 'Auto', '4' => 'IPv4', '6' => 'IPv6'],
                'help' => 'IP version used to connect to Cloudflare edge servers.',
            ],
            [
                'name' => 'TUNNEL_EDGE_BIND_ADDRESS',
                'label' => 'Edge Bind Address',
                'type' => 'text',
                'help' => 'Optional. Local IP address to bind outgoing edge connections to.',
                'placeholder' => 'Leave blank for default',
            ],
            [
                'name' => 'TUNNEL_GRACE_PERIOD',
                'label' => 'Grace Period',
                'type' => 'text',
                'help' => 'Time to wait for in-flight requests during shutdown (e.g. 30s).',
                'placeholder' => '30s',
            ],
            [
                'name' => 'TUNNEL_LOGLEVEL',
                'label' => 'Log Level',
                'type' => 'select',
                'options' => ['info' => 'Info', 'warn' => 'Warn', 'error' => 'Error', 'debug' => 'Debug', 'fatal' => 'Fatal'],
                'help' => 'Verbosity of cloudflared logs.',
            ],
            [
                'name' => 'TUNNEL_ORIGIN_CERT',
                'label' => 'Origin Certificate',
                'type' => 'text',
                'help' => 'Optional. Path to a custom Cloudflare origin certificate.',
                'placeholder' => 'Leave blank if using Tunnel Token',
            ],
        ];
    }

    public function getSettingsFields() {
        return array_merge($this->getBasicSettingsFields(), $this->getAdvancedSettingsFields());
    }
}
?>
