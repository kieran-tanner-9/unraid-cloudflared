<?php
namespace Cloudflared;

class ServiceManager {
    private $config;
    private $serviceScript;
    private $updateScript;
    private $logger;

    public function __construct() {
        $this->config = Config::getInstance();
        $this->logger = Logger::getInstance();
        $this->serviceScript = '/usr/local/emhttp/plugins/cloudflared/scripts/restart.sh';
        $this->updateScript = '/usr/local/emhttp/plugins/cloudflared/scripts/update.sh';
    }

    public function isRunning() {
        $result = $this->execute($this->serviceScript . ' status');
        return trim($result['output']) === 'running';
    }

    public function start() {
        if ($this->isRunning()) {
            $this->logger->log('Attempted to start already running service', 'WARN');
            return ['success' => false, 'message' => 'Service is already running'];
        }

        $this->logger->log('Starting service...', 'INFO');
        $result = $this->execute($this->serviceScript . ' start');

        if ($result['success']) {
            $this->logger->log('Service started successfully', 'INFO');
            $result['message'] = 'Service started successfully';
        } else {
            $this->logger->log('Failed to start service: ' . $result['output'], 'ERROR');
            $result['message'] = $this->formatFriendlyError($result['output']);
        }

        return $result;
    }

    public function stop() {
        if (!$this->isRunning()) {
            $this->logger->log('Attempted to stop already stopped service', 'WARN');
            return ['success' => false, 'message' => 'Service is not running'];
        }

        $this->logger->log('Stopping service...', 'INFO');
        $result = $this->execute($this->serviceScript . ' stop');

        if ($result['success']) {
            $this->logger->log('Service stopped successfully', 'INFO');
            $result['message'] = 'Service stopped successfully';
        } else {
            $this->logger->log('Failed to stop service: ' . $result['output'], 'ERROR');
            $result['message'] = 'Failed to stop service: ' . $result['output'];
        }

        return $result;
    }

    public function restart() {
        $this->logger->log('Restarting service...', 'INFO');
        $result = $this->execute($this->serviceScript . ' restart');

        if ($result['success']) {
            $this->logger->log('Service restarted successfully', 'INFO');
            $result['message'] = 'Service restarted successfully';
        } else {
            $this->logger->log('Failed to restart service: ' . $result['output'], 'ERROR');
            $result['message'] = $this->formatFriendlyError($result['output']);
        }

        return $result;
    }

    public function getUpdateStatus() {
        $result = $this->execute($this->updateScript . ' status');
        $decoded = json_decode($result['output'], true);
        if (is_array($decoded)) {
            return $decoded;
        }
        return [
            'current_version' => 'unknown',
            'latest_version' => 'unknown',
            'update_available' => false,
            'status' => 'unknown',
            'message' => 'Unable to read update status',
            'last_checked' => '',
            'last_updated' => '',
        ];
    }

    public function checkForUpdate() {
        $result = $this->execute($this->updateScript . ' check');
        $decoded = json_decode($result['output'], true);
        return [
            'success' => $result['success'],
            'data' => is_array($decoded) ? $decoded : null,
            'message' => is_array($decoded) ? ($decoded['message'] ?? 'Check completed') : $result['output'],
        ];
    }

    public function runUpdate() {
        $result = $this->execute($this->updateScript . ' update');
        $decoded = json_decode($result['output'], true);
        return [
            'success' => $result['success'],
            'data' => is_array($decoded) ? $decoded : null,
            'message' => is_array($decoded) ? ($decoded['message'] ?? 'Update completed') : $result['output'],
        ];
    }

    public function syncCron() {
        return $this->execute($this->updateScript . ' sync-cron');
    }

    public function getEnvironmentDiagnostics() {
        $dockerRunning = false;
        if (is_dir('/proc')) {
            foreach (glob('/proc/[0-9]*/comm') ?: [] as $commFile) {
                if (trim((string)@file_get_contents($commFile)) === 'cloudflared') {
                    $cgroupFile = dirname($commFile) . '/cgroup';
                    $cgroup = (string)@file_get_contents($cgroupFile);
                    if (preg_match('/(docker|containerd|kubepods|lxc)/', $cgroup)) {
                        $dockerRunning = true;
                        break;
                    }
                }
            }
        }

        $metricsEnabled = $this->config->get('TUNNEL_METRICS_ENABLED', 'disabled') === 'enabled';
        $metrics = (string)$this->config->get('TUNNEL_METRICS', '0.0.0.0:46495');
        $metricsPort = 0;
        $metricsPortInUse = false;

        if ($metricsEnabled && preg_match('/:(\d+)$/', $metrics, $m)) {
            $metricsPort = (int)$m[1];
            if ($metricsPort > 0 && !$this->isRunning()) {
                $check = $this->execute('ss -H -ltn "sport = :' . $metricsPort . '"');
                if ($check['success'] && trim($check['output']) !== '') {
                    $metricsPortInUse = true;
                }
            }
        }

        return [
            'docker_cloudflared_running' => $dockerRunning,
            'metrics_enabled' => $metricsEnabled,
            'metrics_endpoint' => $metrics,
            'metrics_port' => $metricsPort,
            'metrics_port_in_use' => $metricsPortInUse,
        ];
    }

    public function applyConfig($newConfig) {
        $this->logger->log('Applying new configuration...', 'INFO');

        // Normalise and validate everything before saving anything
        $clean = [];
        foreach ($newConfig as $key => $value) {
            if (!is_string($key) || is_array($value)) {
                continue;
            }
            $normalised = Config::normalise($key, $value);

            // Blank token on the Settings page means "keep the saved token"
            if ($key === 'TUNNEL_TOKEN' && $normalised === '' && $this->config->get('TUNNEL_TOKEN') !== '') {
                continue;
            }

            $error = Config::validate($key, $normalised);
            if ($error !== null) {
                $this->logger->log("Rejected configuration value for {$key}", 'WARN');
                return ['success' => false, 'message' => $error];
            }
            $clean[$key] = $normalised;
        }

        $willBeEnabled = ($clean['SERVICE'] ?? $this->config->get('SERVICE')) === 'enabled';
        $tokenAfterSave = $clean['TUNNEL_TOKEN'] ?? $this->config->get('TUNNEL_TOKEN');
        if ($willBeEnabled && $tokenAfterSave === '') {
            return ['success' => false, 'message' => 'Please paste your Cloudflare Tunnel Token before enabling the service.'];
        }
        $newConfig = $clean;

        $wasRunning = $this->isRunning();
        $wasEnabled = $this->config->get('SERVICE') === 'enabled';

        foreach ($newConfig as $key => $value) {
            $this->config->set($key, $value);
        }

        if (!$this->config->save()) {
            $this->logger->log('Failed to save configuration', 'ERROR');
            return ['success' => false, 'message' => 'Failed to save configuration'];
        }

        // Always sync the auto-update cron schedule when settings change
        $this->syncCron();

        if (isset($newConfig['SERVICE'])) {
            if (!$wasEnabled && $willBeEnabled) {
                $this->logger->log('Service newly enabled, starting...', 'INFO');
                return $this->start();
            } elseif ($wasEnabled && !$willBeEnabled) {
                $this->logger->log('Service disabled, stopping...', 'INFO');
                return $this->stop();
            } elseif ($willBeEnabled && $wasEnabled) {
                $this->logger->log('Restarting service to apply changes...', 'INFO');
                return $this->restart();
            } elseif (!$willBeEnabled && $wasRunning) {
                return $this->stop();
            }
        }

        return ['success' => true, 'message' => 'Configuration updated'];
    }

    private function formatFriendlyError($rawOutput) {
        $text = (string)$rawOutput;

        if (preg_match('/Provided Tunnel token is not valid|invalid tunnel token|failed to parse.*token|Unauthorized|401/i', $text)) {
            return 'Your Tunnel Token looks invalid or expired. Please paste the full token from Cloudflare Zero Trust (the long string starting with "eyJ...").';
        }
        if (preg_match('/TUNNEL_TOKEN is required/i', $text)) {
            return 'Please paste your Cloudflare Tunnel Token before starting the service.';
        }
        if (preg_match('/Metrics port (\d+) is already in use/i', $text, $m)) {
            return "Metrics port {$m[1]} is already in use by another app. Choose a different port or turn Prometheus Metrics Off.";
        }
        if (preg_match('/no such host|network is unreachable|i\/o timeout|connection refused/i', $text)) {
            return 'Could not connect to Cloudflare. Please check your server\'s internet and DNS settings (see the Logs tab for details).';
        }
        if (preg_match('/binary not found/i', $text)) {
            return 'The cloudflared binary is missing. Try reinstalling the plugin or running Update Now.';
        }

        return 'Cloudflared failed to start. Check the Logs tab for the full error details.';
    }

    private function execute($command) {
        exec($command . ' 2>&1', $output, $returnCode);
        $output = implode("\n", $output);

        return [
            'success' => $returnCode === 0,
            'output' => $output,
            'code' => $returnCode,
        ];
    }
}
?>
