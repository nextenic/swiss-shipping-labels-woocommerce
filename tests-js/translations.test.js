// Every text of the plugin has a German, French and Italian translation. The
// files are read as bin/build-zip.py puts them into the zip.
const test = require("node:test");
const assert = require("node:assert/strict");
const { execFileSync } = require("node:child_process");
const { mkdtempSync, cpSync, rmSync, readFileSync, readdirSync } = require("node:fs");
const { tmpdir } = require("node:os");
const { join } = require("node:path");

const root = join(__dirname, "..");
const LANGUAGES = ["de_CH", "fr_CH", "it_CH"];
const read = (file) => readFileSync(join(root, file), "utf8");

const copy = mkdtempSync(join(tmpdir(), "plugin-languages-"));
test.after(() => rmSync(copy, { recursive: true, force: true }));
for (const part of ["bin", "includes", "assets", "languages", "swiss-shipping-labels.php", "uninstall.php", "readme.txt"]) {
  cpSync(join(root, part), join(copy, part), { recursive: true });
}
execFileSync("python3", [join(copy, "bin/build-zip.py")]);
const packed = (language, type) => execFileSync("unzip", ["-p", join(copy, "dist/swiss-shipping-labels-wporg.zip"), `swiss-shipping-labels/languages/swiss-shipping-labels-${language}.${type}`]);
const messages = (language) => JSON.parse(packed(language, "json")).locale_data.messages;

/** The texts in the source: singular to plural, null for a text without one. */
function sourceTexts() {
  const php = ["swiss-shipping-labels.php", ...readdirSync(join(root, "includes")).map((file) => `includes/${file}`)];
  const js = readdirSync(join(root, "assets")).filter((file) => file.endsWith(".js")).map((file) => `assets/${file}`);
  const string = "'((?:[^'\\\\]|\\\\.)*)'";
  const call = new RegExp(`\\b(?:(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\\(\\s*${string}|_n\\(\\s*${string},\\s*${string})`, "g");
  const clean = (text) => text.replace(/\\(.)/g, "$1");
  const texts = new Map();
  for (const source of [...php, ...js].map(read)) {
    for (const [, single, one, many] of source.matchAll(call)) {
      texts.set(clean(single ?? one), many === undefined ? null : clean(many));
    }
  }
  for (const field of ["Plugin Name", "Description"]) {
    texts.set(new RegExp(`^ \\* ${field}: +(.+)$`, "m").exec(read("swiss-shipping-labels.php"))[1], null);
  }
  return texts;
}

const placeholders = (text) => (text.match(/%(?:\d\$)?[ds]/g) || []).sort();

test("each language has every text of the plugin, and none that is gone", () => {
  const texts = sourceTexts();
  assert.ok(texts.size > 150, "the texts were found");
  for (const language of LANGUAGES) {
    const { "": header, ...translated } = messages(language);
    assert.equal(header.lang, language);
    assert.deepEqual(Object.keys(translated).sort(), [...texts.keys()].sort(), language);
    for (const [text, plural] of texts) {
      assert.equal(translated[text].length, plural === null ? 1 : 2, `${language}: ${text}`);
      translated[text].forEach((value) => {
        assert.ok(value.trim(), `${language}: ${text}`);
        assert.deepEqual(placeholders(value), placeholders(text), `${language}: ${text}`);
      });
    }
  }
});

test("the .mo files for PHP hold the same texts as the .json files for the scripts", () => {
  for (const language of LANGUAGES) {
    const mo = packed(language, "mo");
    assert.equal(mo.readUInt32LE(0), 0x950412de);
    const entry = (table, i) => {
      const at = mo.readUInt32LE(table) + 8 * i;
      const start = mo.readUInt32LE(at + 4);
      return mo.toString("utf8", start, start + mo.readUInt32LE(at)).split("\0");
    };
    const ids = Array.from({ length: mo.readUInt32LE(8) }, (_, i) => entry(12, i)[0]);
    assert.deepEqual(ids, [...ids].sort((a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b))), "WordPress searches a sorted list");
    const { "": header, ...translated } = messages(language);
    assert.deepEqual(Object.fromEntries(ids.map((id, i) => [id, entry(16, i)]).filter(([id]) => id)), translated);
  }
});
