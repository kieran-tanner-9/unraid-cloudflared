#!/bin/bash
# Hardened Cloudflared service management script for Unraid

DAEMON="cloudflared"
DAEMON_BIN="${CLOUDFLARED_BIN:-/usr/local/sbin/$DAEMON}"
CONFIG="${CLOUDFLARED_CONFIG:-/boot/config/plugins/cloudflared/config/cloudflared.cfg}"
PIDFILE="${CLOUDFLARED_PIDFILE:-/var/run/cloudflared.pid}"
LOGFILE="${CLOUDFLARED_LOGFILE:-/var/log/cloudflared/cloudflared.log}"

mkdir -p "$(dirname "$LOGFILE")"

log() {
    local timestamp
    timestamp="$(date '+%Y-%m-%d %H:%M:%S')"
    echo "$timestamp $1" | tee -a "$LOGFILE"
    command -v logger >/dev/null 2>&1 && logger -t "$DAEMON" "$1" 2>/dev/null || true
}

# Safe config parser: only reads allowlisted KEY="VALUE" pairs without executing shell code
load_config() {
    if [ ! -f "$CONFIG" ]; then
        echo "Configuration file not found: $CONFIG" >&2
        return 1
    fi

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

    local line key val
    while IFS= read -r line || [ -n "$line" ]; do
        # Skip blank lines and comments
        [[ "$line" =~ ^[[:space:]]*$ ]] && continue
        [[ "$line" =~ ^[[:space:]]*# ]] && continue

        if [[ "$line" =~ ^([A-Z0-9_]+)=(.*)$ ]]; then
            key="${BASH_REMATCH[1]}"
            val="${BASH_REMATCH[2]}"
            # Strip surrounding double or single quotes
            if [[ "$val" =~ ^\"(.*)\"$ ]]; then
                val="${BASH_REMATCH[1]}"
                val="${val//\\\"/\"}"
                val="${val//\\\\/\\}"
            elif [[ "$val" =~ ^\'(.*)\'$ ]]; then
                val="${BASH_REMATCH[1]}"
            fi

            case "$key" in
                SERVICE|TUNNEL_TOKEN|TUNNEL_RETRIES|TUNNEL_REGION|\
                TUNNEL_TRANSPORT_PROTOCOL|TUNNEL_EDGE_BIND_ADDRESS|\
                TUNNEL_EDGE_IP_VERSION|TUNNEL_GRACE_PERIOD|\
                TUNNEL_METRICS_ENABLED|TUNNEL_METRICS|TUNNEL_METRICS_CONFLICT|TUNNEL_LOGLEVEL|TUNNEL_ORIGIN_CERT|\
                TUNNEL_REPLICA_HOSTNAME|\
                AUTO_UPDATE|AUTO_UPDATE_SCHEDULE|AUTO_UPDATE_NOTIFY)
                    printf -v "$key" '%s' "$val"
                    ;;
            esac
        fi
    done < "$CONFIG"
}

# Verify that a PID belongs to this host plugin's cloudflared process and NOT a Docker container
is_host_plugin_pid() {
    local pid="$1"
    [[ "$pid" =~ ^[0-9]+$ ]] || return 1
    kill -0 "$pid" 2>/dev/null || return 1

    # On Linux/Unraid, verify via /proc that it is not inside a container and matches our host binary
    if [ -d "/proc/$pid" ]; then
        if [ -r "/proc/$pid/cgroup" ] && grep -Eq '(docker|containerd|kubepods|lxc)' "/proc/$pid/cgroup" 2>/dev/null; then
            return 1
        fi
        if [ -r "/proc/$pid/comm" ] && [ "$(cat "/proc/$pid/comm" 2>/dev/null)" != "$DAEMON" ]; then
            return 1
        fi
        if [ -L "/proc/$pid/exe" ]; then
            local exe_path
            exe_path="$(readlink -f "/proc/$pid/exe" 2>/dev/null || true)"
            if [ -n "$exe_path" ] && [ "$exe_path" != "$DAEMON_BIN" ] && [ "$exe_path" != "$DAEMON_BIN (deleted)" ]; then
                return 1
            fi
        fi
    fi

    return 0
}

get_pid() {
    if [ -f "$PIDFILE" ]; then
        local pid
        pid="$(cat "$PIDFILE" 2>/dev/null | tr -d '[:space:]')"
        if is_host_plugin_pid "$pid"; then
            echo "$pid"
            return 0
        fi
    fi

    # Fallback: only match host plugin processes (never Docker containers)
    local cand
    for cand in $(pgrep -x "$DAEMON" 2>/dev/null); do
        if is_host_plugin_pid "$cand"; then
            echo "$cand"
            return 0
        fi
    done
    return 1
}

is_running() {
    [ -n "$(get_pid)" ]
}

is_port_in_use() {
    local port="$1"
    if command -v ss >/dev/null 2>&1; then
        ss -H -ltn "sport = :$port" 2>/dev/null | grep -q .
        return $?
    elif command -v netstat >/dev/null 2>&1; then
        netstat -ltn 2>/dev/null | awk '{print $4}' | grep -Eq "[:.]${port}$"
        return $?
    fi
    return 1
}

start_daemon() {
    if [ "$SERVICE" != "enabled" ]; then
        log "Service is disabled, not starting"
        return 0
    fi

    if is_running; then
        log "Service already running (PID: $(get_pid))"
        return 0
    fi

    if [ ! -x "$DAEMON_BIN" ]; then
        log "ERROR: Cloudflared binary not found or not executable: $DAEMON_BIN"
        return 1
    fi

    if [ -z "$TUNNEL_TOKEN" ]; then
        log "ERROR: TUNNEL_TOKEN is required but not set"
        return 1
    fi

    log "Starting $DAEMON..."

    local effective_metrics="127.0.0.1:0"
    if [ "$TUNNEL_METRICS_ENABLED" = "enabled" ]; then
        effective_metrics="${TUNNEL_METRICS:-0.0.0.0:46495}"
        local metrics_port="${effective_metrics##*:}"
        local metrics_host="${effective_metrics%:*}"
        [ -z "$metrics_host" ] && metrics_host="0.0.0.0"

        if [[ "$metrics_port" =~ ^[0-9]+$ ]] && [ "$metrics_port" -gt 0 ]; then
            if is_port_in_use "$metrics_port"; then
                case "$TUNNEL_METRICS_CONFLICT" in
                    fail)
                        log "ERROR: Metrics port $metrics_port is already in use by another service (such as Unraid or Docker). Refusing to start as configured (TUNNEL_METRICS_CONFLICT=fail)."
                        return 1
                        ;;
                    random_port)
                        log "WARN: Metrics port $metrics_port is already in use — choosing a random free port (${metrics_host}:0) so the tunnel still starts"
                        effective_metrics="${metrics_host}:0"
                        ;;
                    disable_temp|*)
                        log "WARN: Metrics port $metrics_port is already in use — temporarily turning off external metrics (loopback-only 127.0.0.1:0) so the tunnel stays up"
                        effective_metrics="127.0.0.1:0"
                        ;;
                esac
            fi
        fi
    fi

    # Build environment array — pass TUNNEL_TOKEN via env so it is never visible in ps aux
    local env_args=(
        "TUNNEL_TOKEN=$TUNNEL_TOKEN"
        "NO_AUTOUPDATE=true"
    )
    [ -n "$TUNNEL_RETRIES" ]            && env_args+=("TUNNEL_RETRIES=$TUNNEL_RETRIES")
    [ -n "$TUNNEL_REGION" ]             && env_args+=("TUNNEL_REGION=$TUNNEL_REGION")
    [ -n "$TUNNEL_TRANSPORT_PROTOCOL" ] && env_args+=("TUNNEL_TRANSPORT_PROTOCOL=$TUNNEL_TRANSPORT_PROTOCOL")
    [ -n "$TUNNEL_EDGE_BIND_ADDRESS" ]  && env_args+=("TUNNEL_EDGE_BIND_ADDRESS=$TUNNEL_EDGE_BIND_ADDRESS")
    [ -n "$TUNNEL_EDGE_IP_VERSION" ]    && env_args+=("TUNNEL_EDGE_IP_VERSION=$TUNNEL_EDGE_IP_VERSION")
    [ -n "$TUNNEL_GRACE_PERIOD" ]       && env_args+=("TUNNEL_GRACE_PERIOD=$TUNNEL_GRACE_PERIOD")
    [ -n "$effective_metrics" ]         && env_args+=("TUNNEL_METRICS=$effective_metrics")
    [ -n "$TUNNEL_LOGLEVEL" ]           && env_args+=("TUNNEL_LOGLEVEL=$TUNNEL_LOGLEVEL")
    [ -n "$TUNNEL_ORIGIN_CERT" ]        && env_args+=("TUNNEL_ORIGIN_CERT=$TUNNEL_ORIGIN_CERT")

    if [ -n "$TUNNEL_REPLICA_HOSTNAME" ]; then
        if [[ ! "$TUNNEL_REPLICA_HOSTNAME" =~ ^[a-zA-Z0-9]([a-zA-Z0-9._-]{0,61}[a-zA-Z0-9])?$ ]]; then
            log "WARN: Invalid TUNNEL_REPLICA_HOSTNAME '$TUNNEL_REPLICA_HOSTNAME' — using system hostname instead"
            nohup env "${env_args[@]}" "$DAEMON_BIN" tunnel run >> "$LOGFILE" 2>&1 < /dev/null &
        elif command -v unshare >/dev/null 2>&1; then
            log "Using isolated replica hostname: $TUNNEL_REPLICA_HOSTNAME"
            nohup unshare --uts -- /bin/bash -c 'hostname "$1" && shift && exec "$@"' _ "$TUNNEL_REPLICA_HOSTNAME" env "${env_args[@]}" "$DAEMON_BIN" tunnel run >> "$LOGFILE" 2>&1 < /dev/null &
        else
            log "WARN: 'unshare' not available — using system hostname instead of '$TUNNEL_REPLICA_HOSTNAME'"
            nohup env "${env_args[@]}" "$DAEMON_BIN" tunnel run >> "$LOGFILE" 2>&1 < /dev/null &
        fi
    else
        nohup env "${env_args[@]}" "$DAEMON_BIN" tunnel run >> "$LOGFILE" 2>&1 < /dev/null &
    fi
    local pid=$!

    sleep 2
    if kill -0 "$pid" 2>/dev/null; then
        echo "$pid" > "$PIDFILE"
        log "Service started successfully (PID: $pid)"
        return 0
    else
        local recent_lines
        recent_lines="$(tail -n 5 "$LOGFILE" 2>/dev/null || true)"
        log "ERROR: Service failed to start"
        if [ -n "$recent_lines" ]; then
            echo "$recent_lines"
        fi
        rm -f "$PIDFILE"
        return 1
    fi
}

stop_daemon() {
    local pids
    pids="$(get_pid)"

    if [ -n "$pids" ]; then
        log "Stopping $DAEMON (PID: $pids)..."

        for pid in $pids; do
            kill "$pid" 2>/dev/null

            local timeout=15
            while [ "$timeout" -gt 0 ] && kill -0 "$pid" 2>/dev/null; do
                sleep 1
                timeout=$((timeout - 1))
            done

            if kill -0 "$pid" 2>/dev/null; then
                kill -9 "$pid" 2>/dev/null
                log "Forced termination of PID $pid"
            fi
        done

        log "Service stopped"
    else
        log "Service not running"
    fi

    rm -f "$PIDFILE"
}

load_config || exit 1

case "$1" in
    start)
        start_daemon
        ;;
    stop)
        stop_daemon
        ;;
    restart)
        if [ "$SERVICE" = "enabled" ]; then
            stop_daemon
            sleep 1
            start_daemon
        else
            log "Service is disabled, stopping only"
            stop_daemon
        fi
        ;;
    status)
        if is_running; then
            echo "running"
            exit 0
        else
            echo "stopped"
            exit 1
        fi
        ;;
    *)
        echo "Usage: $0 {start|stop|restart|status}"
        exit 1
        ;;
esac

exit $?
