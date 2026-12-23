#!/usr/bin/env python3
"""Builds dist/swiss-shipping-labels-wporg.zip and dist/swiss-shipping-labels-woocommerce.zip.

Only SWISSLABELS_CHANNEL in includes/channel.php differs between the two.

    python3 bin/build-zip.py [--api-base https://woo.app.example.com --label test]

--api-base replaces DEFAULT_API in includes/class-connector.php, for a test
build that talks to another environment without a wp-config.php setting.
--label is then required and names the zips
swiss-shipping-labels-<channel>-<label>.zip, so they never look like the
production zips.
"""
import argparse
import re
import shutil
import zipfile
from pathlib import Path
from urllib.parse import urlparse

parser = argparse.ArgumentParser()
parser.add_argument("--api-base", help="https URL of the WooCommerce app host")
parser.add_argument("--label", help="name part for a --api-base build, e.g. dev")
args = parser.parse_args()
if bool(args.api_base) != bool(args.label):
    parser.error("--api-base and --label go together")
if args.label and not re.fullmatch(r"[a-z0-9]+", args.label):
    parser.error("--label must be lower-case letters and digits, e.g. dev")
suffix = f"-{args.label}" if args.label else ""
if args.api_base:
    url = urlparse(args.api_base)
    if url.scheme != "https" or not url.hostname or url.path not in ("", "/") or url.query:
        parser.error("--api-base must be an https origin, e.g. https://woo.app.example.com")
    api_base = f"https://{url.netloc}"

root = Path(__file__).resolve().parent.parent
dist = root / "dist"
shutil.rmtree(dist, ignore_errors=True)
dist.mkdir()

top = ["swiss-shipping-labels.php", "uninstall.php", "readme.txt"]
folders = ["includes", "languages", "assets"]
files = top + [str(p.relative_to(root)) for f in folders for p in sorted((root / f).rglob("*")) if p.is_file()]


def replace_once(data, pattern, value):
    data, n = re.subn(pattern, value.encode(), data)
    assert n == 1, pattern
    return data


for channel in ("wporg", "woocommerce"):
    path = dist / f"swiss-shipping-labels-{channel}{suffix}.zip"
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for rel in files:
            data = (root / rel).read_bytes()
            if rel == "includes/channel.php":
                data = replace_once(data, rb"define\( 'SWISSLABELS_CHANNEL', '[a-z]*' \);", f"define( 'SWISSLABELS_CHANNEL', '{channel}' );")
            if args.api_base and rel == "includes/class-connector.php":
                data = replace_once(data, rb"const DEFAULT_API = '[^']*';", f"const DEFAULT_API = '{api_base}';")
            z.writestr(f"swiss-shipping-labels/{rel}", data)
    print(path, path.stat().st_size)
