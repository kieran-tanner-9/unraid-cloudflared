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
        $this->config[$key] = self::normalise($key, $value);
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

    /**
     * Normalise a submitted value (trim, strip control chars, extract pasted token).
     */
    public static function normalise($key, $value) {
        $clean = str_replace(["\r", "\n", "\0"], '', trim((string)$value));
        if ($key === 'TUNNEL_TOKEN' && preg_match('/(?:service\s+install|--token)\s+([^\s"\']+)/i', $clean, $m)) {
            $clean = $m[1];
        }
        return $clean;
    }

    /**
     * Validate a submitted value. Returns null if valid, or a plain-English error.
     */
    public static function validate($key, $value) {
        $allowed = [
            'SERVICE' => ['enabled', 'disabled'],
            'TUNNEL_REGION' => ['', 'us'],
            'TUNNEL_TRANSPORT_PROTOCOL' => ['auto', 'quic', 'http2'],
            'TUNNEL_EDGE_IP_VERSION' => ['auto', '4', '6'],
            'TUNNEL_METRICS_ENABLED' => ['enabled', 'disabled'],
            'TUNNEL_METRICS_CONFLICT' => ['disable_temp', 'random_port', 'fail'],
            'TUNNEL_LOGLEVEL' => ['info', 'warn', 'error', 'debug', 'fatal'],
            'AUTO_UPDATE' => ['enabled', 'disabled'],
            'AUTO_UPDATE_SCHEDULE' => ['6h', 'daily', 'weekly'],
            'AUTO_UPDATE_NOTIFY' => ['enabled', 'disabled'],
        ];

        if (isset($allowed[$key])) {
            return in_array($value, $allowed[$key], true) ? null : "Invalid value for {$key}.";
        }

        switch ($key) {
            case 'TUNNEL_TOKEN':
                if ($value === '') {
                    return null;
                }
                return preg_match('/^[A-Za-z0-9_\-+\/=.]{40,4096}$/', $value)
                    ? null
                    : 'That doesn\'t look like a Cloudflare Tunnel Token. Paste the long string starting with "eyJ..." from Cloudflare Zero Trust.';

            case 'TUNNEL_REPLICA_HOSTNAME':
                if ($value === '') {
                    return null;
                }
                return preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $value)
                    ? null
                    : 'Replica Hostname must be a single word or words separated by hyphens (e.g. tower or tower-backup).';

            case 'TUNNEL_RETRIES':
                return (ctype_digit($value) && (int)$value >= 1 && (int)$value <= 20)
                    ? null
                    : 'Retry Count must be a whole number between 1 and 20.';

            case 'TUNNEL_GRACE_PERIOD':
                return preg_match('/^\d{1,4}(ms|s|m|h)$/', $value)
                    ? null
                    : 'Grace Period must be a number followed by ms, s, m or h (e.g. 30s).';

            case 'TUNNEL_METRICS':
                if ($value === '') {
                    return null;
                }
                if (!preg_match('/^(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.\-]+):(\d{1,5})$/', $value, $m) || (int)$m[2] > 65535) {
                    return 'Metrics Endpoint must be an address and port, e.g. 0.0.0.0:46495 or 127.0.0.1:46495.';
                }
                return null;

            case 'TUNNEL_EDGE_BIND_ADDRESS':
                return ($value === '' || filter_var($value, FILTER_VALIDATE_IP) !== false)
                    ? null
                    : 'Edge Bind Address must be a valid IP address, or left blank.';

            case 'TUNNEL_ORIGIN_CERT':
                return ($value === '' || (preg_match('/^\/[A-Za-z0-9._\/\-]+$/', $value) && strpos($value, '..') === false))
                    ? null
                    : 'Origin Certificate must be an absolute file path (e.g. /boot/config/plugins/cloudflared/cert.pem), or left blank.';
        }

        return null;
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
                'help' => 'Required for tunnel authentication. Get this from Cloudflare Zero Trust → Networks → Tunnels. For security it is never shown again once saved — leave blank to keep your current token, or paste a new one to replace it.',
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
