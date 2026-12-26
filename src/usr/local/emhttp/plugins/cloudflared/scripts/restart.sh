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
    TUNNEL_METRICS="0.0.0.0:46495"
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
                TUNNEL_METRICS|TUNNEL_LOGLEVEL|TUNNEL_ORIGIN_CERT|\
                TUNNEL_REPLICA_HOSTNAME|\
                AUTO_UPDATE|AUTO_UPDATE_SCHEDULE|AUTO_UPDATE_NOTIFY)
                    printf -v "$key" '%s' "$val"
                    ;;
            esac
        fi
    done < "$CONFIG"
}

get_pid() {
    if [ -f "$PIDFILE" ]; then
        local pid
        pid="$(cat "$PIDFILE" 2>/dev/null | tr -d '[:space:]')"
        if [[ "$pid" =~ ^[0-9]+$ ]] && kill -0 "$pid" 2>/dev/null; then
            if [ ! -r "/proc/$pid/comm" ] || [ "$(cat "/proc/$pid/comm" 2>/dev/null)" = "$DAEMON" ]; then
                echo "$pid"
                return 0
            fi
        fi
    fi

    # Fallback: exact process name match so scripts containing "cloudflared" are never matched
    pgrep -x "$DAEMON" 2>/dev/null | head -n 1
}

is_running() {
    [ -n "$(get_pid)" ]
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
    [ -n "$TUNNEL_METRICS" ]            && env_args+=("TUNNEL_METRICS=$TUNNEL_METRICS")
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
        log "ERROR: Service failed to start"
        log "Last few lines of log:"
        tail -n 5 "$LOGFILE" | while IFS= read -r line; do
            log "  $line"
        done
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
