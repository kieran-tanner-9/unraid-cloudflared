# unraid-cloudflared

<p>
  <a href="https://github.com/kieran-tanner-9/unraid-cloudflared/releases"><img alt="Release" src="https://img.shields.io/github/v/release/kieran-tanner-9/unraid-cloudflared?style=flat-square"></a>
  <a href="https://github.com/kieran-tanner-9/unraid-cloudflared/commits/main"><img alt="Last Commit" src="https://img.shields.io/github/last-commit/kieran-tanner-9/unraid-cloudflared/main?style=flat-square"></a>
  <a href="https://github.com/kieran-tanner-9/unraid-cloudflared/actions/workflows/release.yml"><img alt="Release Build" src="https://img.shields.io/github/actions/workflow/status/kieran-tanner-9/unraid-cloudflared/release.yml?label=release&style=flat-square"></a>
  <a href="https://github.com/kieran-tanner-9/unraid-cloudflared/actions/workflows/auto-update-plugin.yml"><img alt="Auto-Update" src="https://img.shields.io/github/actions/workflow/status/kieran-tanner-9/unraid-cloudflared/auto-update-plugin.yml?branch=main&label=auto-update&style=flat-square"></a>
  <a href="https://github.com/kieran-tanner-9/unraid-cloudflared/issues"><img alt="Issues" src="https://img.shields.io/github/issues-raw/kieran-tanner-9/unraid-cloudflared?style=flat-square"></a>
  <a href="LICENSE"><img alt="Licence" src="https://img.shields.io/github/license/kieran-tanner-9/unraid-cloudflared?style=flat-square"></a>
  <img alt="Unraid Plugin" src="https://img.shields.io/badge/Unraid-Plugin-F15A2C?style=flat-square&logo=unraid&logoColor=white">
  <img alt="Cloudflare Tunnel" src="https://img.shields.io/badge/Cloudflare-Tunnel-111111?style=flat-square&logo=cloudflare&logoColor=F38020">
  <a href="https://buymeacoffee.com/kierantanner9"><img alt="Buy Me a Coffee" src="https://img.shields.io/badge/Buy%20Me%20a%20Coffee-ffdd00?style=flat-square&logo=buy-me-a-coffee&logoColor=black"></a>
</p>

A native **Unraid OS plugin** for [Cloudflare Tunnel (`cloudflared`)](https://github.com/cloudflare/cloudflared), built so you can still reach your Unraid server remotely even when the array or Docker cannot start (for example, after a failed drive or during array maintenance).

Based on [mmatongo/unraid-cloudflared](https://github.com/mmatongo/unraid-cloudflared), with automatic security updates, USB flash persistence, automatic rollback, Docker co-existence, a custom replica hostname option, and a simple first-time setup wizard.

## Why Use a Plugin Instead of Docker?

- **Starts on boot before the array or Docker:** Unraid loads `.plg` plugins straight from your USB flash drive (`/boot/config/plugins/`) during system startup, without needing your array, cache pools, or Docker service.
- **Keeps remote access working when things go wrong:** Even if drives fail and Docker containers cannot start, your Cloudflare Tunnel stays online so you can still access the Unraid WebGUI or SSH to fix the problem.
- **Safe to run alongside Docker as a backup replica:** If you already run `cloudflared` in Docker, you can run this plugin side by side on the same server for high availability. Process checks are isolated to the native host binary (`/usr/local/sbin/cloudflared`) and ignore Docker/containerd/LXC cgroups, so installing, stopping, updating, or removing the plugin will never touch your Docker container.

## Key Features

- **3-Step Quick Setup Wizard:** On a fresh install (before a token is saved), the WebGUI walks you through pasting your Tunnel Token, setting an optional Replica Hostname, choosing whether to expose Prometheus Metrics (**Off** by default), and setting your auto-update schedule. Once set up, extra tuning options live neatly under a collapsible **Advanced Tunnel Settings** section.
- **Custom Replica Hostname:** Optionally set a custom **Replica Hostname** so you can easily tell this plugin apart from a Docker replica in Cloudflare Zero Trust (**Tunnels → Replicas**). It runs `cloudflared` inside a private Linux UTS namespace (`unshare --uts`), so your Unraid server's actual hostname is never changed.
- **Opt-in Prometheus Metrics & Port Clash Protection:** Prometheus Metrics is **Off** by default (keeping `cloudflared`'s internal listener loopback-only so it never clashes with the Unraid WebGUI or host-network Docker containers). If you turn it **On**, you choose both your port and what happens if that port is already taken: **Temporarily turn off metrics** (default — safest to ensure the tunnel always starts on boot), **Choose a random free port**, or **Fail to start**.
- **Live Docker Co-Existence Banner:** Automatically detects when a Docker `cloudflared` container is running on the same Unraid server and confirms both are safely isolated.

## Automatic Security Updates

`cloudflared` is kept up to date automatically in two ways:

1. **Built-in On-Server Auto-Updater (enabled by default):**
   - Runs on Unraid's native cron scheduler (`/boot/config/plugins/cloudflared/cloudflared.cron` via `update_cron`). You can choose **Every 6 Hours**, **Daily**, or **Weekly** in the WebGUI, or click **Check Now** / **Update Now** at any time.
   - Checks the official `cloudflare/cloudflared` GitHub Releases and **strictly verifies the SHA256 checksum** before installing anything (if the checksum is missing or does not match, the update is cancelled).
   - **Survives reboots:** Verified updates are saved to your USB flash drive (`/boot/config/plugins/cloudflared/cloudflared-auto`). On reboot, the plugin compares the saved version with the bundled version and always boots the newer one, so restarting your server never rolls back a security fix.
   - **Automatic rollback:** If a newly downloaded `cloudflared` binary fails to start, the plugin automatically restores the previous working binary and restarts the tunnel so you are not locked out.
   - Sends Unraid WebGUI notifications when an update succeeds or fails.
2. **Automated GitHub Releases & Dependabot:**
   - A daily GitHub Actions workflow checks for new `cloudflare/cloudflared` releases, rebuilds `plugin/cloudflared.plg` and the deterministic `.txz` package, and publishes a new GitHub Release so Unraid's Plugin Manager can update the plugin itself as well.
   - Dependabot runs weekly to keep the repository's GitHub Actions workflows up to date.

## Security Hardening

- Your `TUNNEL_TOKEN` is passed via an environment variable rather than command-line arguments, keeping it hidden from `ps aux`. Once saved, it is never sent back to the browser, and it is redacted from the Logs tab.
- The configuration file (`/boot/config/plugins/cloudflared/config/cloudflared.cfg`) is stored with `0600` permissions and parsed safely without running it through a shell.
- Every setting is validated on the server before it is saved (allowed values only for dropdowns, and strict formats for the token, hostname, ports, addresses and paths).
- All state-changing WebGUI endpoints only accept `POST` requests (which Unraid's `local_prepend.php` validates against `csrf_token` via `hash_equals()` before unsetting the token), and [Security.php](src/usr/local/emhttp/plugins/cloudflared/include/Security.php) verifies that check ran — with a fail-closed fallback against `/var/local/emhttp/var.ini` if invoked outside `local_prepend.php`.
- Log rotation uses `copytruncate`, so rotating logs never restarts or drops your active tunnel connection.

## Reporting a Security Issue

If you spot a security problem, please open a [GitHub issue](https://github.com/kieran-tanner-9/unraid-cloudflared/issues) (or message me privately first if it's sensitive). Thanks to everyone who has reported issues so far.

## Installation

### Community Applications (Recommended)

This plugin is listed in **Unraid Community Applications**:

1. Open the **Apps** tab in your Unraid WebGUI.
2. Search for **`Cloudflared`** and select the plugin by **Kieran Tanner**.
3. Click **Install**.
4. Open **Settings** → **Network Services** → **Cloudflared** and follow the 3-step Quick Setup.

### Manual Installation (or Specific Version)

If you prefer to install manually or pin a specific release:

1. In your Unraid WebGUI, go to **Plugins** → **Install Plugin**.
2. Paste the plugin URL below:
   ```text
   https://raw.githubusercontent.com/kieran-tanner-9/unraid-cloudflared/main/plugin/cloudflared.plg
   ```
   *(You can also install directly from the latest release: `https://github.com/kieran-tanner-9/unraid-cloudflared/releases/latest/download/cloudflared.plg`, or pick a specific version's `cloudflared.plg` from [GitHub Releases](https://github.com/kieran-tanner-9/unraid-cloudflared/releases).)*
3. Click **Install**.
4. Open **Settings** → **Network Services** → **Cloudflared** and follow the 3-step Quick Setup.

## Uninstall

1. In your Unraid WebGUI, go to **Plugins** and click **Remove** next to **Cloudflared**.
2. Your configuration and logs are kept by default in case you reinstall later. To delete everything completely, run this in the Unraid terminal:
   ```bash
   rm -rf /boot/config/plugins/cloudflared /var/log/cloudflared
   ```
