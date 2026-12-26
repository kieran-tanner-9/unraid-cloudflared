#!/bin/bash

cloudflared_log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1"
    command -v logger >/dev/null 2>&1 && logger -t cloudflared-install "$1" 2>/dev/null || true
}

cloudflared_create_default_config() {
    local config_file="/boot/config/plugins/cloudflared/config/cloudflared.cfg"

    if [ ! -f "$config_file" ]; then
        cloudflared_log "Creating default configuration..."
        mkdir -p "$(dirname "$config_file")"
        cat > "$config_file" <<'EOL'
# Cloudflared configuration
SERVICE="disabled"
TUNNEL_TOKEN=""
TUNNEL_RETRIES="5"
TUNNEL_REGION=""
TUNNEL_TRANSPORT_PROTOCOL="auto"
TUNNEL_EDGE_BIND_ADDRESS=""
TUNNEL_EDGE_IP_VERSION="auto"
TUNNEL_GRACE_PERIOD="30s"
TUNNEL_METRICS_ENABLED="disabled"
TUNNEL_METRICS="0.0.0.0:46495"
TUNNEL_METRICS_CONFLICT="disable_temp"
TUNNEL_LOGLEVEL="info"
TUNNEL_ORIGIN_CERT=""
TUNNEL_REPLICA_HOSTNAME=""
AUTO_UPDATE="enabled"
AUTO_UPDATE_SCHEDULE="daily"
AUTO_UPDATE_NOTIFY="enabled"
EOL
        chmod 600 "$config_file"
    fi
}

cloudflared_setup_logging() {
    local log_dir="/var/log/cloudflared"
    mkdir -p "$log_dir"
    chmod 755 "$log_dir"

    cat > "/etc/logrotate.d/cloudflared" <<'EOL'
/var/log/cloudflared/cloudflared.log {
    daily
    rotate 7
    compress
    delaycompress
    missingok
    notifempty
    copytruncate
    create 644 nobody users
}
EOL
}
