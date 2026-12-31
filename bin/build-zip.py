#!/usr/bin/env python3
"""Builds dist/swiss-shipping-labels-wporg.zip and dist/swiss-shipping-labels-woocommerce.zip.

Only SWISSLABELS_CHANNEL in includes/channel.php differs between the two.
languages/*.po goes in as .mo (PHP texts) and .json (script texts).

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
import ast
import json
import re
import shutil
import struct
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
folders = ["includes", "assets"]
files = top + [str(p.relative_to(root)) for f in folders for p in sorted((root / f).rglob("*")) if p.is_file()]


def read_po(path):
    """The entries of a .po file: {msgid or (msgid, plural): [translations]}; "" is the header."""
    entries = {}
    for block in re.split(r"\n\s*\n", path.read_text("utf-8")):
        entry, key = {}, None
        for line in block.splitlines():
            if line.startswith("#") or not line.strip():
                continue
            start = re.match(r'(msg\S+) (?=")', line)
            if start:
                key = start[1]
                line = line[start.end():]
            entry[key] = entry.get(key, "") + ast.literal_eval(line)
        if entry:
            msgid = entry["msgid"]
            plural = entry.get("msgid_plural")
            entries[(msgid, plural) if plural else msgid] = [entry[k] for k in sorted(entry) if k.startswith("msgstr")]
    return entries


def to_mo(entries):
    """The entries as a GNU .mo file."""
    pairs = sorted(("\0".join(k) if isinstance(k, tuple) else k).encode() + b"\1" + "\0".join(v).encode() for k, v in entries.items())
    ids, texts = zip(*(p.split(b"\1", 1) for p in pairs))
    n = len(pairs)
    offset = 28 + 16 * n
    tables, data = b"", b""
    for part in (ids, texts):
        for value in part:
            tables += struct.pack("<II", len(value), offset + len(data))
            data += value + b"\0"
    return struct.pack("<7I", 0x950412DE, 0, n, 28, 28 + 8 * n, 0, offset) + tables + data


def to_json(entries):
    """The entries in the form wp.i18n.setLocaleData() reads."""
    header = dict(line.split(": ", 1) for line in entries[""][0].splitlines())
    messages = {"": {"domain": "messages", "lang": header["Language"], "plural-forms": header["Plural-Forms"]}}
    messages.update({(k[0] if isinstance(k, tuple) else k): v for k, v in entries.items() if k})
    return json.dumps({"locale_data": {"messages": messages}}, ensure_ascii=False).encode()


translations = {}
for po in sorted((root / "languages").glob("*.po")):
    entries = read_po(po)
    translations[f"languages/{po.stem}.mo"] = to_mo(entries)
    translations[f"languages/{po.stem}.json"] = to_json(entries)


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
        assert n == 5, n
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
        for rel, data in translations.items():
            z.writestr(f"{folder}/{rel}", data)
    print(path, path.stat().st_size)
