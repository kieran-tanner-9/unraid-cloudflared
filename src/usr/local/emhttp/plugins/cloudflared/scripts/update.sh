#!/bin/bash
# Security-first auto-updater for Cloudflared on Unraid
# - Queries official cloudflare/cloudflared GitHub Releases API
# - Strictly verifies SHA256 checksum before installing
# - Persists updated binary to USB flash so reboots never downgrade
# - Automatically rolls back if cloudflared fails to restart after update
# - Manages native Unraid cron schedule (/boot/config/plugins/cloudflared/cloudflared.cron)

set -uo pipefail

DAEMON_BIN="${CLOUDFLARED_BIN:-/usr/local/sbin/cloudflared}"
FLASH_DIR="${CLOUDFLARED_FLASH_DIR:-/boot/config/plugins/cloudflared}"
CONFIG="${CLOUDFLARED_CONFIG:-$FLASH_DIR/config/cloudflared.cfg}"
STATUS_FILE="${CLOUDFLARED_STATUS_FILE:-$FLASH_DIR/config/update_status.json}"
CRON_FILE="${CLOUDFLARED_CRON_FILE:-$FLASH_DIR/cloudflared.cron}"
RESTART_SCRIPT="${CLOUDFLARED_RESTART_SCRIPT:-/usr/local/emhttp/plugins/cloudflared/scripts/restart.sh}"
UPDATE_SCRIPT_PATH="${CLOUDFLARED_UPDATE_SCRIPT:-/usr/local/emhttp/plugins/cloudflared/scripts/update.sh}"
LOGFILE="${CLOUDFLARED_LOGFILE:-/var/log/cloudflared/cloudflared.log}"
LOCKFILE="${CLOUDFLARED_LOCKFILE:-/var/run/cloudflared-update.lock}"
NOTIFY_SCRIPT="${UNRAID_NOTIFY_SCRIPT:-/usr/local/emhttp/webGui/scripts/notify}"
GITHUB_API_URL="${CLOUDFLARED_GITHUB_API_URL:-https://api.github.com/repos/cloudflare/cloudflared/releases/latest}"

mkdir -p "$(dirname "$LOGFILE")" "$(dirname "$STATUS_FILE")" "$FLASH_DIR"

log() {
    local level="$1"
    shift
    local msg="$*"
    local ts
    ts="$(date '+%Y-%m-%d %H:%M:%S')"
    echo "[$ts] [$level] [updater] $msg" >> "$LOGFILE"
    command -v logger >/dev/null 2>&1 && logger -t cloudflared-updater "[$level] $msg" 2>/dev/null || true
}

notify_unraid() {
    local importance="$1" # normal | warning | alert
    local subject="$2"
    local description="$3"

    if [ "${AUTO_UPDATE_NOTIFY:-enabled}" != "enabled" ]; then
        return 0
    fi

    if [ -x "$NOTIFY_SCRIPT" ]; then
        "$NOTIFY_SCRIPT" -e "Cloudflared Auto-Update" -s "$subject" -d "$description" -i "$importance" >/dev/null 2>&1 || true
    fi
}

load_config() {
    AUTO_UPDATE="enabled"
    AUTO_UPDATE_SCHEDULE="daily"
    AUTO_UPDATE_NOTIFY="enabled"
    SERVICE="disabled"

    [ -f "$CONFIG" ] || return 0

    local line key val
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ ^[[:space:]]*$ ]] && continue
        [[ "$line" =~ ^[[:space:]]*# ]] && continue
        if [[ "$line" =~ ^([A-Z0-9_]+)=(.*)$ ]]; then
            key="${BASH_REMATCH[1]}"
            val="${BASH_REMATCH[2]}"
            if [[ "$val" =~ ^\"(.*)\"$ ]]; then
                val="${BASH_REMATCH[1]}"
            elif [[ "$val" =~ ^\'(.*)\'$ ]]; then
                val="${BASH_REMATCH[1]}"
            fi
            case "$key" in
                AUTO_UPDATE|AUTO_UPDATE_SCHEDULE|AUTO_UPDATE_NOTIFY|SERVICE)
                    printf -v "$key" '%s' "$val"
                    ;;
            esac
        fi
    done < "$CONFIG"
}

get_installed_version() {
    if [ -x "$DAEMON_BIN" ]; then
        local out ver
        out="$("$DAEMON_BIN" --version 2>&1 || true)"
        ver="$(echo "$out" | grep -Eo '[0-9]{4}\.[0-9]+\.[0-9]+([a-zA-Z0-9._-]*)?' | head -n 1)"
        if [ -n "$ver" ]; then
            echo "$ver"
            return 0
        fi
    fi
    echo "unknown"
}

# Compare two versions: returns 0 if $1 is strictly newer than $2
is_newer_version() {
    local latest="$1"
    local current="$2"
    if [ "$current" = "unknown" ] || [ -z "$current" ]; then
        return 0
    fi
    if [ "$latest" = "$current" ]; then
        return 1
    fi
    local highest
    highest="$(printf '%s\n%s\n' "$current" "$latest" | sort -V | tail -n 1)"
    [ "$highest" = "$latest" ]
}

sha256_file() {
    local file="$1"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$file" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$file" | awk '{print $1}'
    else
        return 1
    fi
}

# Parse GitHub Releases JSON using PHP (always available on Unraid) with python3 fallback
parse_release_json() {
    local json_file="$1"

    if command -v php >/dev/null 2>&1; then
        php -r '
            $data = json_decode(file_get_contents($argv[1]), true);
            if (!is_array($data) || empty($data["tag_name"])) { exit(1); }
            $tag = trim($data["tag_name"]);
            $url = "";
            $sha = "";
            foreach (($data["assets"] ?? []) as $asset) {
                if (($asset["name"] ?? "") === "cloudflared-linux-amd64") {
                    $url = $asset["browser_download_url"] ?? "";
                    if (!empty($asset["digest"]) && str_starts_with($asset["digest"], "sha256:")) {
                        $sha = substr($asset["digest"], 7);
                    }
                    break;
                }
            }
            if ($sha === "" && !empty($data["body"])) {
                if (preg_match("/^cloudflared-linux-amd64:\s*([a-fA-F0-9]{64})\s*$/m", $data["body"], $m)) {
                    $sha = strtolower($m[1]);
                }
            }
            if ($url === "") {
                $url = "https://github.com/cloudflare/cloudflared/releases/download/{$tag}/cloudflared-linux-amd64";
            }
            echo $tag . "\n" . $url . "\n" . strtolower($sha) . "\n";
        ' "$json_file"
    elif command -v python3 >/dev/null 2>&1; then
        python3 -c '
import json, re, sys
data = json.load(open(sys.argv[1]))
tag = data.get("tag_name", "").strip()
if not tag: sys.exit(1)
url, sha = "", ""
for asset in data.get("assets", []):
    if asset.get("name") == "cloudflared-linux-amd64":
        url = asset.get("browser_download_url", "")
        digest = asset.get("digest") or ""
        if digest.startswith("sha256:"):
            sha = digest[7:]
        break
if not sha and data.get("body"):
    m = re.search(r"^cloudflared-linux-amd64:\s*([a-fA-F0-9]{64})\s*$", data["body"], re.M)
    if m: sha = m.group(1)
if not url:
    url = f"https://github.com/cloudflare/cloudflared/releases/download/{tag}/cloudflared-linux-amd64"
print(tag)
print(url)
print(sha.lower())
' "$json_file"
    else
        return 1
    fi
}

write_status() {
    local current_ver="$1"
    local latest_ver="$2"
    local update_avail="$3"
    local status="$4"
    local message="$5"
    local now
    now="$(date '+%Y-%m-%d %H:%M:%S')"

    local last_updated=""
    if [ "$status" = "updated" ]; then
        last_updated="$now"
    elif [ -f "$STATUS_FILE" ]; then
        if command -v php >/dev/null 2>&1; then
            last_updated="$(php -r '$d = json_decode(@file_get_contents($argv[1]), true); echo $d["last_updated"] ?? "";' "$STATUS_FILE" 2>/dev/null || true)"
        elif command -v python3 >/dev/null 2>&1; then
            last_updated="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("last_updated",""))' "$STATUS_FILE" 2>/dev/null || true)"
        fi
    fi

    if command -v php >/dev/null 2>&1; then
        php -r '
            $payload = [
                "current_version" => $argv[1],
                "latest_version" => $argv[2],
                "update_available" => ($argv[3] === "true"),
                "status" => $argv[4],
                "message" => $argv[5],
                "last_checked" => $argv[6],
                "last_updated" => $argv[7],
            ];
            file_put_contents($argv[8], json_encode($payload, JSON_PRETTY_PRINT) . "\n");
        ' "$current_ver" "$latest_ver" "$update_avail" "$status" "$message" "$now" "$last_updated" "$STATUS_FILE"
    elif command -v python3 >/dev/null 2>&1; then
        python3 -c '
import json, sys
payload = {
    "current_version": sys.argv[1],
    "latest_version": sys.argv[2],
    "update_available": (sys.argv[3] == "true"),
    "status": sys.argv[4],
    "message": sys.argv[5],
    "last_checked": sys.argv[6],
    "last_updated": sys.argv[7],
}
with open(sys.argv[8], "w") as f:
    json.dump(payload, f, indent=2)
    f.write("\n")
' "$current_ver" "$latest_ver" "$update_avail" "$status" "$message" "$now" "$last_updated" "$STATUS_FILE"
    fi
}

fetch_latest_metadata() {
    local tmp_json
    tmp_json="$(mktemp /tmp/cloudflared-release.XXXXXX)"

    if ! curl -fsSL --max-time 30 \
        -H "Accept: application/vnd.github+json" \
        -H "User-Agent: unraid-cloudflared-plugin" \
        "$GITHUB_API_URL" -o "$tmp_json" 2>/dev/null; then
        rm -f "$tmp_json"
        return 1
    fi

    local parsed
    if ! parsed="$(parse_release_json "$tmp_json")"; then
        rm -f "$tmp_json"
        return 1
    fi
    rm -f "$tmp_json"

    LATEST_VERSION="$(echo "$parsed" | sed -n '1p')"
    DOWNLOAD_URL="$(echo "$parsed" | sed -n '2p')"
    EXPECTED_SHA256="$(echo "$parsed" | sed -n '3p')"

    if [ -z "$LATEST_VERSION" ] || [ -z "$DOWNLOAD_URL" ]; then
        return 1
    fi
    return 0
}

cmd_check() {
    local current_ver
    current_ver="$(get_installed_version)"

    if ! fetch_latest_metadata; then
        log "ERROR" "Failed to query latest cloudflared release from GitHub"
        write_status "$current_ver" "unknown" "false" "error" "Failed to check GitHub Releases API"
        cat "$STATUS_FILE"
        return 1
    fi

    if is_newer_version "$LATEST_VERSION" "$current_ver"; then
        log "INFO" "Update available: $current_ver -> $LATEST_VERSION"
        write_status "$current_ver" "$LATEST_VERSION" "true" "update_available" "Update available: $current_ver -> $LATEST_VERSION"
    else
        log "INFO" "Cloudflared is up to date ($current_ver)"
        write_status "$current_ver" "$LATEST_VERSION" "false" "up_to_date" "Cloudflared is up to date ($current_ver)"
    fi

    cat "$STATUS_FILE"
    return 0
}

cmd_update() {
    local force="false"
    if [ "${1:-}" = "--force" ]; then
        force="true"
    fi

    # Prevent concurrent updates
    if command -v flock >/dev/null 2>&1; then
        exec 9>"$LOCKFILE"
        if ! flock -n 9; then
            log "WARN" "Another update is already in progress"
            echo '{"status":"busy","message":"Another update is already in progress"}'
            return 1
        fi
    fi

    local current_ver
    current_ver="$(get_installed_version)"

    log "INFO" "Checking for cloudflared updates (installed: $current_ver)..."
    if ! fetch_latest_metadata; then
        log "ERROR" "Failed to fetch latest release metadata from GitHub"
        write_status "$current_ver" "unknown" "false" "error" "Failed to fetch release metadata from GitHub"
        notify_unraid "warning" "Cloudflared update check failed" "Could not fetch latest release metadata from GitHub."
        cat "$STATUS_FILE"
        return 1
    fi

    if [ "$force" != "true" ] && ! is_newer_version "$LATEST_VERSION" "$current_ver"; then
        log "INFO" "Cloudflared is already up to date ($current_ver)"
        write_status "$current_ver" "$LATEST_VERSION" "false" "up_to_date" "Cloudflared is already up to date ($current_ver)"
        cat "$STATUS_FILE"
        return 0
    fi

    if [ -z "$EXPECTED_SHA256" ] || ! [[ "$EXPECTED_SHA256" =~ ^[a-f0-9]{64}$ ]]; then
        log "ERROR" "Refusing to update to $LATEST_VERSION: official SHA256 checksum missing or invalid"
        write_status "$current_ver" "$LATEST_VERSION" "true" "error" "Aborted: official SHA256 checksum missing in release metadata"
        notify_unraid "alert" "Cloudflared update aborted" "Official SHA256 checksum was missing for release $LATEST_VERSION."
        cat "$STATUS_FILE"
        return 1
    fi

    local tmp_bin backup_bin
    tmp_bin="$(mktemp /tmp/cloudflared-new.XXXXXX)"
    backup_bin="$(mktemp /tmp/cloudflared-bak.XXXXXX)"
    trap 'rm -f "${tmp_bin:-}" "${backup_bin:-}"' EXIT

    log "INFO" "Downloading cloudflared $LATEST_VERSION from $DOWNLOAD_URL..."
    if ! curl -fsSL --max-time 120 "$DOWNLOAD_URL" -o "$tmp_bin" 2>/dev/null; then
        log "ERROR" "Failed to download cloudflared $LATEST_VERSION"
        write_status "$current_ver" "$LATEST_VERSION" "true" "error" "Failed to download cloudflared $LATEST_VERSION"
        notify_unraid "warning" "Cloudflared update failed" "Download failed for version $LATEST_VERSION."
        cat "$STATUS_FILE"
        return 1
    fi

    local actual_sha256
    actual_sha256="$(sha256_file "$tmp_bin")"
    if [ "$actual_sha256" != "$EXPECTED_SHA256" ]; then
        log "ERROR" "SHA256 mismatch for $LATEST_VERSION (expected: $EXPECTED_SHA256, got: $actual_sha256)"
        write_status "$current_ver" "$LATEST_VERSION" "true" "error" "SHA256 checksum verification failed"
        notify_unraid "alert" "Cloudflared security alert" "SHA256 verification failed for downloaded binary $LATEST_VERSION. Update aborted."
        cat "$STATUS_FILE"
        return 1
    fi

    chmod 0755 "$tmp_bin"

    # Smoke-test the downloaded binary before swapping
    if ! "$tmp_bin" --version >/dev/null 2>&1; then
        log "ERROR" "Downloaded binary failed execution test (--version)"
        write_status "$current_ver" "$LATEST_VERSION" "true" "error" "Downloaded binary failed verification test"
        notify_unraid "alert" "Cloudflared update failed" "Downloaded binary $LATEST_VERSION failed execution check."
        cat "$STATUS_FILE"
        return 1
    fi

    # Determine whether service was running before update
    local was_running="false"
    if [ -x "$RESTART_SCRIPT" ] && "$RESTART_SCRIPT" status >/dev/null 2>&1; then
        was_running="true"
    fi

    # Back up existing binary for rollback
    local had_backup="false"
    if [ -f "$DAEMON_BIN" ]; then
        cp -p "$DAEMON_BIN" "$backup_bin"
        had_backup="true"
    fi

    # Stop service cleanly before replacing binary
    if [ "$was_running" = "true" ]; then
        "$RESTART_SCRIPT" stop >/dev/null 2>&1 || true
    fi

    # Install new binary atomically into live rootfs
    local install_tmp="${DAEMON_BIN}.new.$$"
    cp "$tmp_bin" "$install_tmp" && chmod 0755 "$install_tmp" && mv -f "$install_tmp" "$DAEMON_BIN"
    if [ $? -ne 0 ]; then
        log "ERROR" "Failed to install new binary to $DAEMON_BIN"
        rm -f "$install_tmp"
        if [ "$had_backup" = "true" ]; then
            cp -p "$backup_bin" "$DAEMON_BIN"
            [ "$was_running" = "true" ] && "$RESTART_SCRIPT" start >/dev/null 2>&1 || true
        fi
        write_status "$current_ver" "$LATEST_VERSION" "true" "error" "Failed to replace cloudflared binary"
        cat "$STATUS_FILE"
        return 1
    fi

    # Restart service if it was running; rollback automatically if startup fails
    if [ "$was_running" = "true" ]; then
        if ! "$RESTART_SCRIPT" start >/dev/null 2>&1; then
            log "ERROR" "New cloudflared $LATEST_VERSION failed to start — rolling back to $current_ver!"
            if [ "$had_backup" = "true" ]; then
                cp -p "$backup_bin" "$DAEMON_BIN"
                chmod 0755 "$DAEMON_BIN"
                "$RESTART_SCRIPT" start >/dev/null 2>&1 || true
            fi
            write_status "$current_ver" "$LATEST_VERSION" "true" "rollback" "Update to $LATEST_VERSION failed to start; rolled back to $current_ver"
            notify_unraid "alert" "Cloudflared update rolled back" "Version $LATEST_VERSION failed to start and was automatically rolled back to $current_ver."
            cat "$STATUS_FILE"
            return 1
        fi
    fi

    # Persist verified binary to USB flash so reboots keep the security update
    local flash_bin_tmp="$FLASH_DIR/cloudflared-auto.tmp.$$"
    if cp "$tmp_bin" "$flash_bin_tmp" && mv -f "$flash_bin_tmp" "$FLASH_DIR/cloudflared-auto"; then
        printf '%s\n' "$LATEST_VERSION" > "$FLASH_DIR/cloudflared-auto.version"
        printf '%s\n' "$EXPECTED_SHA256" > "$FLASH_DIR/cloudflared-auto.sha256"
        log "INFO" "Persisted cloudflared $LATEST_VERSION to USB flash ($FLASH_DIR/cloudflared-auto)"
    else
        rm -f "$flash_bin_tmp"
        log "WARN" "Updated live binary to $LATEST_VERSION, but failed to persist to USB flash"
    fi

    log "INFO" "Successfully updated cloudflared: $current_ver -> $LATEST_VERSION"
    write_status "$LATEST_VERSION" "$LATEST_VERSION" "false" "updated" "Successfully updated from $current_ver to $LATEST_VERSION"
    notify_unraid "normal" "Cloudflared updated to $LATEST_VERSION" "Cloudflared was automatically updated from $current_ver to $LATEST_VERSION (SHA256 verified)."
    cat "$STATUS_FILE"
    return 0
}

cmd_sync_cron() {
    load_config

    if [ "$AUTO_UPDATE" = "enabled" ]; then
        local cron_expr
        case "$AUTO_UPDATE_SCHEDULE" in
            6h)
                cron_expr="15 */6 * * *"
                ;;
            weekly)
                cron_expr="15 3 * * 0"
                ;;
            daily|*)
                cron_expr="15 3 * * *"
                ;;
        esac

        cat > "$CRON_FILE" <<EOF
# Cloudflared automatic security updates (managed by unraid-cloudflared plugin)
$cron_expr $UPDATE_SCRIPT_PATH update >/dev/null 2>&1
EOF
        log "INFO" "Synced auto-update cron schedule ($AUTO_UPDATE_SCHEDULE: $cron_expr)"
    else
        if [ -f "$CRON_FILE" ]; then
            rm -f "$CRON_FILE"
            log "INFO" "Removed auto-update cron schedule (auto-update disabled)"
        fi
    fi

    if command -v update_cron >/dev/null 2>&1; then
        update_cron >/dev/null 2>&1 || true
    fi
    return 0
}

cmd_status() {
    local current_ver
    current_ver="$(get_installed_version)"

    if [ -f "$STATUS_FILE" ]; then
        if command -v php >/dev/null 2>&1; then
            php -r '
                $d = json_decode(@file_get_contents($argv[1]), true);
                if (!is_array($d)) { $d = []; }
                $d["current_version"] = $argv[2];
                echo json_encode($d, JSON_PRETTY_PRINT) . "\n";
            ' "$STATUS_FILE" "$current_ver"
            return 0
        fi
        cat "$STATUS_FILE"
        return 0
    fi

    printf '{"current_version":"%s","latest_version":"unknown","update_available":false,"status":"never_checked","message":"Not checked yet","last_checked":"","last_updated":""}\n' "$current_ver"
}

load_config

case "${1:-}" in
    version)
        get_installed_version
        ;;
    check)
        cmd_check
        ;;
    update)
        cmd_update "${2:-}"
        ;;
    sync-cron)
        cmd_sync_cron
        ;;
    status)
        cmd_status
        ;;
    *)
        echo "Usage: $0 {version|check|update [--force]|sync-cron|status}" >&2
        exit 1
        ;;
esac
