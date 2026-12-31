<?php
namespace Cloudflared;

class Logger {
    private static $instance = null;
    private $logFile;
    private $maxLogSize = 5242880;

    private function __construct() {
        $this->logFile = '/var/log/cloudflared/cloudflared.log';
        $this->ensureLogDirectory();
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function ensureLogDirectory() {
        $logDir = dirname($this->logFile);
        if (!file_exists($logDir)) {
            @mkdir($logDir, 0755, true);
            @chown($logDir, 'nobody');
            @chgrp($logDir, 'users');
        }

        if (!file_exists($this->logFile)) {
            @touch($this->logFile);
            @chmod($this->logFile, 0644);
            @chown($this->logFile, 'nobody');
            @chgrp($this->logFile, 'users');
        }
    }

    private function rotate() {
        if (file_exists($this->logFile) && filesize($this->logFile) > $this->maxLogSize) {
            $backupFile = $this->logFile . '.' . date('Y-m-d-H-i-s');
            @rename($this->logFile, $backupFile);
            @chmod($backupFile, 0644);
            @chown($backupFile, 'nobody');
            @chgrp($backupFile, 'users');
            $this->ensureLogDirectory();

            $backups = glob($this->logFile . '.*') ?: [];
            rsort($backups);
            foreach (array_slice($backups, 5) as $oldBackup) {
                @unlink($oldBackup);
            }
        }
    }

    public function log($message, $level = 'INFO') {
        $this->rotate();

        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[$timestamp] [$level] $message\n";
        @file_put_contents($this->logFile, $logMessage, FILE_APPEND | LOCK_EX);
    }

    public function getLines($count = 150) {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $lines = @file($this->logFile);
        if (!is_array($lines)) {
            return [];
        }
        $lines = array_reverse($lines);
        return array_slice($lines, 0, $count);
    }

    public function clear() {
        @file_put_contents($this->logFile, '', LOCK_EX);
        $this->log('Log cleared', 'INFO');
    }

    public function getLogPath() {
        return $this->logFile;
    }

    public function getFormattedLogs() {
        $output = '';
        $logs = $this->getLines();
        if (empty($logs)) {
            return "<div class='log-line'>No logs available</div>";
        }

        // Never show the saved tunnel token in the WebGUI, even if it ends up in a log line
        $token = '';
        if (class_exists('\\Cloudflared\\Config')) {
            $token = (string)Config::getInstance()->get('TUNNEL_TOKEN', '');
        }

        foreach ($logs as $line) {
            if ($token !== '' && strlen($token) >= 20) {
                $line = str_replace($token, '[REDACTED]', $line);
            }
            $cls = 'log-line';
            if (preg_match('/\b(ERR|ERROR|FTL|FATAL)\b/i', $line)) {
                $cls .= ' log-line-error';
            } elseif (preg_match('/\b(WRN|WARN|WARNING)\b/i', $line)) {
                $cls .= ' log-line-warn';
            }
            $output .= "<div class='{$cls}'>" . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . "</div>";
        }
        return $output;
    }
}
?>
