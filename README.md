# unraid-cloudflared

A native **Unraid OS plugin** for [Cloudflare Tunnel (`cloudflared`)](https://github.com/cloudflare/cloudflared), built so you can still reach your Unraid server remotely even when the array or Docker cannot start (for example, after a failed drive or during array maintenance).

Based on [mmatongo/unraid-cloudflared](https://github.com/mmatongo/unraid-cloudflared), with automatic security updates, USB flash persistence, automatic rollback, and extra security hardening.

## Why Use a Plugin Instead of Docker?

- **Starts on boot before the array or Docker:** Unraid loads `.plg` plugins straight from your USB flash drive (`/boot/config/plugins/`) during system startup, without needing your array, cache pools, or Docker service.
- **Keeps remote access working when things go wrong:** Even if drives fail and Docker containers cannot start, your Cloudflare Tunnel stays online so you can still access the Unraid WebGUI or SSH to fix the problem.

## Automatic Security Updates

`cloudflared` is kept up to date automatically in two ways:

1. **Built-in On-Server Auto-Updater (enabled by default):**
   - Runs on Unraid's native cron scheduler (`/boot/config/plugins/cloudflared/cloudflared.cron` via `update_cron`). You can choose **Every 6 Hours**, **Daily**, or **Weekly** in the WebGUI, or click **Update Now** at any time.
   - Checks the official `cloudflare/cloudflared` GitHub Releases and **strictly verifies the SHA256 checksum** before installing anything (if the checksum is missing or does not match, the update is cancelled).
   - **Survives reboots:** Verified updates are saved to your USB flash drive (`/boot/config/plugins/cloudflared/cloudflared-auto`). On reboot, the plugin compares the saved version with the bundled version and always boots the newer one, so restarting your server never rolls back a security fix.
   - **Automatic rollback:** If a newly downloaded `cloudflared` binary fails to start, the plugin automatically restores the previous working binary and restarts the tunnel so you are not locked out.
   - Sends Unraid WebGUI notifications when an update succeeds or fails.
2. **Automated GitHub Releases (GitHub Actions):**
   - A daily GitHub Actions workflow checks for new `cloudflare/cloudflared` releases, rebuilds `plugin/cloudflared.plg` and the `.txz` package, and publishes a new GitHub Release so Unraid's Plugin Manager can update the plugin itself as well.

## Security Hardening

- Your `TUNNEL_TOKEN` is passed via an environment variable rather than command-line arguments, keeping it hidden from `ps aux`.
- The configuration file (`/boot/config/plugins/cloudflared/config/cloudflared.cfg`) is stored with `0600` permissions and parsed safely without running it through a shell.
- All WebGUI actions include Unraid `csrf_token` validation.
- Log rotation uses `copytruncate`, so rotating logs never restarts or drops your active tunnel connection.

## Installation

1. In your Unraid WebGUI, go to **Plugins** → **Install Plugin**.
2. Paste the plugin URL below:
   ```text
   https://raw.githubusercontent.com/kieran-tanner-9/unraid-cloudflared/main/plugin/cloudflared.plg
   ```
3. Click **Install**.
4. Open **Settings** → **Network Services** → **Cloudflared**, enable the service, paste your Cloudflare Zero Trust Tunnel Token, and click **Apply**.

## Local Build

```bash
# Full build (downloads and SHA256-verifies cloudflared, builds .txz, generates plugin/cloudflared.plg)
python3 build.py

# Offline/local package build (skips downloading the Linux binary)
python3 build.py --skip-download

# Fetch the latest cloudflared release version and SHA256, then rebuild
python3 build.py --fetch-latest
```
