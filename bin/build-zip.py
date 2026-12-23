#!/usr/bin/env python3
"""Builds dist/swiss-shipping-labels-wporg.zip and dist/swiss-shipping-labels-woocommerce.zip.

Only SWISSLABELS_CHANNEL in includes/channel.php differs between the two.

    python3 bin/build-zip.py [--api-base https://woo.app.example.com --label test]

--api-base replaces DEFAULT_API in includes/class-connector.php, for a test
build that talks to another environment without a wp-config.php setting.
--label is then required. It makes a separate plugin that can be installed
next to the release one: zips swiss-shipping-labels-<channel>-<label>.zip with
the folder swiss-shipping-labels-<label>/, "(LABEL)" in the plugin name, the
menu and the page title, and its own options and REST key name, so the two
connections never mix. Only one of them can be active at a time.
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


folder = f"swiss-shipping-labels{suffix}"


def labelled(rel, data):
    """The changes that make a --label build its own plugin."""
    if rel == "swiss-shipping-labels.php":
        data = replace_once(data, rb"(Plugin Name: +[^\r\n]+)", f"\\1 ({args.label.upper()})")
    if rel == "includes/channel.php":
        data = replace_once(data, rb"define\( 'SWISSLABELS_BUILD', '' \);", f"define( 'SWISSLABELS_BUILD', '{args.label}' );")
    if rel == "includes/class-connector.php":
        data = replace_once(data, rb"const DEFAULT_API = '[^']*';", f"const DEFAULT_API = '{api_base}';")
        data = replace_once(data, rb"const APP_NAME    = 'Swiss Shipping Labels';", f"const APP_NAME    = 'Swiss Shipping Labels ({args.label.upper()})';")
        data, n = re.subn(rb"(const [A-Z_]+ += ')swisslabels_", f"\\1swisslabels_{args.label}_".encode(), data)
        assert n == 6, n
    return data


for channel in ("wporg", "woocommerce"):
    path = dist / f"swiss-shipping-labels-{channel}{suffix}.zip"
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        for rel in files:
            data = (root / rel).read_bytes()
            if rel == "includes/channel.php":
                data = replace_once(data, rb"define\( 'SWISSLABELS_CHANNEL', '[a-z]*' \);", f"define( 'SWISSLABELS_CHANNEL', '{channel}' );")
            if args.label:
                data = labelled(rel, data)
            z.writestr(f"{folder}/{rel}", data)
    print(path, path.stat().st_size)
