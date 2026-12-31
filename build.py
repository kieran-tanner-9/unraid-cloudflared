#!/usr/bin/env python3

import argparse
import hashlib
import json
import logging
import os
import re
import shutil
import subprocess
import tarfile
import urllib.request
from datetime import datetime
from pathlib import Path


class CloudflaredBuilder:
    REQUIRED_CONFIG_KEYS = {
        'version',
        'cloudflaredVersion',
        'cloudflaredSHA256',
        'packageVersion',
        'author',
        'githubRepository',
    }

    def __init__(self, skip_download: bool = False):
        self.skip_download = skip_download
        self._setup_paths()
        self._setup_logging()
        self._load_config()

    def _setup_paths(self) -> None:
        self.root_dir = Path(__file__).parent.absolute()
        self.build_dir = self.root_dir / 'build'
        self.package_dir = self.build_dir / 'package'
        self.plugin_dir = self.build_dir / 'plugin'

    def _setup_logging(self) -> None:
        logging.basicConfig(
            format='%(asctime)s - %(levelname)s - %(message)s',
            level=logging.INFO,
            datefmt='%Y-%m-%d %H:%M:%S',
        )
        self.logger = logging.getLogger(__name__)

    def _load_config(self) -> None:
        config_path = self.root_dir / 'plugin' / 'cloudflared.json'
        try:
            with open(config_path, 'r', encoding='utf-8') as f:
                self.config = json.load(f)

            missing_keys = self.REQUIRED_CONFIG_KEYS - set(self.config.keys())
            if missing_keys:
                raise ValueError(f"missing required config keys: {missing_keys}")
        except FileNotFoundError:
            raise SystemExit(f"E: configuration file not found: {config_path}")
        except json.JSONDecodeError as e:
            raise SystemExit(f"E: invalid JSON in {config_path}: {e}")
        except ValueError as e:
            raise SystemExit(str(e))

    def _save_config(self) -> None:
        config_path = self.root_dir / 'plugin' / 'cloudflared.json'
        with open(config_path, 'w', encoding='utf-8') as f:
            json.dump(self.config, f, indent=4)
            f.write('\n')

    def fetch_latest_cloudflared(self) -> bool:
        """Query GitHub Releases API for latest cloudflared version & SHA256.
        Returns True if cloudflaredVersion changed.
        """
        self.logger.info("Checking GitHub Releases for latest cloudflared version...")
        headers = {
            'Accept': 'application/vnd.github+json',
            'User-Agent': 'unraid-cloudflared-builder',
        }
        github_token = os.environ.get('GITHUB_TOKEN', '').strip()
        if github_token:
            headers['Authorization'] = f'Bearer {github_token}'

        req = urllib.request.Request(
            'https://api.github.com/repos/cloudflare/cloudflared/releases/latest',
            headers=headers,
        )
        with urllib.request.urlopen(req, timeout=30) as resp:
            data = json.loads(resp.read().decode('utf-8'))

        tag = data.get('tag_name', '').strip()
        if not tag:
            raise ValueError("GitHub API response missing tag_name")

        sha256 = ''
        for asset in data.get('assets', []):
            if asset.get('name') == 'cloudflared-linux-amd64':
                digest = asset.get('digest') or ''
                if digest.startswith('sha256:'):
                    sha256 = digest[7:].lower()
                break

        if not sha256 and data.get('body'):
            match = re.search(
                r'^cloudflared-linux-amd64:\s*([a-fA-F0-9]{64})\s*$',
                data['body'],
                re.MULTILINE,
            )
            if match:
                sha256 = match.group(1).lower()

        if not sha256:
            raise ValueError(f"Could not find SHA256 checksum for cloudflared-linux-amd64 in release {tag}")

        changed = (
            self.config.get('cloudflaredVersion') != tag
            or self.config.get('cloudflaredSHA256') != sha256
        )

        if changed:
            self.config['cloudflaredVersion'] = tag
            self.config['cloudflaredSHA256'] = sha256
            self.config['version'] = tag
            self._save_config()

        self.logger.info(
            f"Latest cloudflared: {tag} (SHA256: {sha256}, changed={changed})"
        )
        return changed

    def setup_directories(self) -> None:
        self.logger.info("Setting up build directories...")
        if self.package_dir.exists():
            shutil.rmtree(self.package_dir)
        for directory in [self.build_dir, self.package_dir, self.plugin_dir]:
            directory.mkdir(parents=True, exist_ok=True)

    def download_cloudflared(self) -> None:
        if self.skip_download:
            self.logger.info("Skipping cloudflared binary download (--skip-download)")
            return

        version = self.config['cloudflaredVersion']
        self.logger.info(f"Downloading cloudflared {version}...")

        binary_url = (
            f"https://github.com/cloudflare/cloudflared/releases/download/"
            f"{version}/cloudflared-linux-amd64"
        )
        output_path = self.build_dir / 'cloudflared'

        subprocess.run(
            ['curl', '-fsSL', '-o', str(output_path), binary_url],
            check=True,
        )

        self._verify_sha256(output_path, self.config['cloudflaredSHA256'])
        output_path.chmod(0o755)
        self.logger.info("Binary download and SHA256 verification successful")

    def _verify_sha256(self, file_path: Path, expected_hash: str) -> None:
        sha256 = hashlib.sha256(file_path.read_bytes()).hexdigest()
        if sha256 != expected_hash:
            raise ValueError(
                f"SHA256 verification failed\n"
                f"expected: {expected_hash}\n"
                f"got: {sha256}"
            )

    def create_txz_archive(self, source_dir: Path, output_file: Path) -> None:
        self.logger.info(f"Creating Slackware TXZ archive: {output_file}")

        def normalize_tarinfo(ti: tarfile.TarInfo) -> tarfile.TarInfo:
            ti.uid = 0
            ti.gid = 0
            ti.uname = 'root'
            ti.gname = 'root'
            ti.mtime = 0
            if ti.isdir():
                ti.mode = 0o755
            elif ti.issym():
                ti.mode = 0o777
            elif ti.name.endswith('.sh'):
                ti.mode = 0o755
            else:
                ti.mode = 0o644
            return ti

        with tarfile.open(output_file, 'w:xz', preset=9) as tar:
            for root, dirs, files in os.walk(source_dir):
                dirs.sort()
                files.sort()
                root_path = Path(root)
                for name in dirs + files:
                    full_path = root_path / name
                    rel_path = full_path.relative_to(source_dir)
                    tar.add(
                        full_path,
                        arcname=f"./{rel_path.as_posix()}",
                        recursive=False,
                        filter=normalize_tarinfo,
                    )

        self.logger.info("Archive created successfully")

    def build_utils_package(self) -> None:
        self.logger.info("Building utils package...")
        pkg_root = self.package_dir / 'root'
        plugin_path = pkg_root / 'usr' / 'local' / 'emhttp' / 'plugins' / 'cloudflared'
        plugin_path.mkdir(parents=True, exist_ok=True)

        src_plugin_path = self.root_dir / 'src' / 'usr' / 'local' / 'emhttp' / 'plugins' / 'cloudflared'
        if not src_plugin_path.exists():
            raise ValueError(f"Source plugin directory not found: {src_plugin_path}")

        shutil.copytree(src_plugin_path, plugin_path, dirs_exist_ok=True)

        self._create_icon_symlink(plugin_path)
        self._set_permissions(plugin_path)
        self._verify_package_contents(plugin_path)
        self._create_and_hash_package(pkg_root)

    def _verify_package_contents(self, plugin_path: Path) -> None:
        required_files = [
            'Cloudflared.page',
            'README.md',
            'assets/css/styles.php',
            'assets/js/app.php',
            'images/cloudflared.png',
            'include/Config.php',
            'include/Logger.php',
            'include/Security.php',
            'include/ServiceManager.php',
            'include/install_functions.sh',
            'include/ajax/fetch_logs.php',
            'include/ajax/log_clear.php',
            'include/ajax/service_handler.php',
            'scripts/install.sh',
            'scripts/restart.sh',
            'scripts/update.sh',
        ]

        missing = [f for f in required_files if not (plugin_path / f).is_file()]
        if missing:
            raise ValueError(f"Missing files in package: {', '.join(missing)}")

        self.logger.info("Package contents verified successfully")

    def _create_icon_symlink(self, plugin_path: Path) -> None:
        icon_symlink = plugin_path / 'cloudflared.png'
        if icon_symlink.is_symlink() or icon_symlink.exists():
            icon_symlink.unlink()
        os.symlink('images/cloudflared.png', str(icon_symlink))

    def _set_permissions(self, plugin_path: Path) -> None:
        for item in plugin_path.rglob('*'):
            if item.is_symlink():
                continue
            if item.is_file():
                item.chmod(0o755 if item.name.endswith('.sh') else 0o644)
            elif item.is_dir():
                item.chmod(0o755)

    def _create_and_hash_package(self, pkg_root: Path) -> None:
        package_file = self.build_dir / f"cloudflared-utils-{self.config['packageVersion']}-noarch-1.txz"
        self.create_txz_archive(pkg_root, package_file)

        self.config['packageSHA256'] = hashlib.sha256(package_file.read_bytes()).hexdigest()
        self._save_config()
        self.logger.info(f"Package SHA256: {self.config['packageSHA256']}")

    def generate_plugin_file(self) -> None:
        self.logger.info("Generating plugin file...")
        template_path = self.root_dir / 'plugin' / 'cloudflared.plg.template'
        template = template_path.read_text(encoding='utf-8')

        replacements = {
            '{{VERSION}}': self.config['version'],
            '{{CLOUDFLARED_VERSION}}': self.config['cloudflaredVersion'],
            '{{CLOUDFLARED_SHA256}}': self.config['cloudflaredSHA256'],
            '{{PACKAGE_VERSION}}': self.config['packageVersion'],
            '{{PACKAGE_SHA256}}': self.config['packageSHA256'],
            '{{AUTHOR}}': self.config['author'],
            '{{REPOSITORY}}': self.config['githubRepository'],
            '{{BRANCH}}': self.config.get('githubBranch', 'main'),
            '{{MINVER}}': self.config.get('minver', '6.11.5'),
        }

        content = template
        for key, value in replacements.items():
            content = content.replace(key, str(value))

        plugin_file = self.plugin_dir / 'cloudflared.plg'
        plugin_file.write_text(content, encoding='utf-8')

        repo_plugin_file = self.root_dir / 'plugin' / 'cloudflared.plg'
        shutil.copy2(plugin_file, repo_plugin_file)
        self.logger.info(f"Plugin file generated and copied to {repo_plugin_file}")

    def build(self) -> None:
        start_time = datetime.now()
        self.logger.info(f"Starting build process at {start_time}")
        self.setup_directories()
        self.download_cloudflared()
        self.build_utils_package()
        self.generate_plugin_file()
        self.logger.info(f"Build completed successfully (Duration: {datetime.now() - start_time})")


def main() -> None:
    parser = argparse.ArgumentParser(description='Build Unraid Cloudflared plugin')
    parser.add_argument(
        '--skip-download',
        action='store_true',
        help='Skip downloading and verifying the cloudflared binary (useful for offline builds)',
    )
    parser.add_argument(
        '--fetch-latest',
        action='store_true',
        help='Fetch latest cloudflared release version and SHA256 from GitHub before building',
    )
    parser.add_argument(
        '--only-if-changed',
        action='store_true',
        help='With --fetch-latest, skip building if cloudflaredVersion has not changed',
    )
    args = parser.parse_args()

    builder = CloudflaredBuilder(skip_download=args.skip_download)
    if args.fetch_latest:
        changed = builder.fetch_latest_cloudflared()
        if args.only_if_changed and not changed:
            builder.logger.info("No new cloudflared release; skipping build.")
            return
    builder.build()


if __name__ == '__main__':
    main()
