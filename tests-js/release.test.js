// The release workflow reads the version with sed and uploads the zips that
// bin/build-zip.py writes. These tests fail when one side changes without the
// other.
const test = require("node:test");
const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");

const root = join(__dirname, "..");
const read = (file) => readFileSync(join(root, file), "utf8");
const workflow = read(".github/workflows/release.yml");

test("the plugin Version and the readme Stable tag match, in the form the workflow reads", () => {
  const version = /^ \* Version: *([0-9.]+)/m.exec(read("swiss-shipping-labels.php"))?.[1];
  const stable = /^Stable tag: *([0-9.]+)/m.exec(read("readme.txt"))?.[1];
  assert.match(version, /^\d+\.\d+\.\d+$/);
  assert.equal(stable, version);
  assert.ok(workflow.includes("s/^ \\* Version: *\\([0-9.]*\\).*/\\1/p"));
  assert.ok(workflow.includes("s/^Stable tag: *\\([0-9.]*\\).*/\\1/p"));
});

test("the release uploads exactly the zips the build script writes", () => {
  const script = read("bin/build-zip.py");
  assert.ok(script.includes('for channel in ("wporg", "woocommerce")'));
  assert.ok(script.includes('f"swiss-shipping-labels-{channel}{suffix}.zip"'));
  assert.ok(script.includes('suffix = f"-{args.label}" if args.label else ""'), "without --label the names have no suffix");
  assert.ok(workflow.includes("python3 bin/build-zip.py"));
  for (const channel of ["wporg", "woocommerce"]) {
    assert.ok(workflow.includes(`dist/swiss-shipping-labels-${channel}.zip`), channel);
  }
});

test("--api-base builds both zips with that host as the built-in API, and the plain build keeps prod", () => {
  const { execFileSync } = require("node:child_process");
  const { mkdtempSync, cpSync, rmSync } = require("node:fs");
  const { tmpdir } = require("node:os");
  const copy = mkdtempSync(join(tmpdir(), "plugin-build-"));
  try {
    for (const part of ["bin", "includes", "languages", "assets", "swiss-shipping-labels.php", "uninstall.php", "readme.txt"]) {
      cpSync(join(root, part), join(copy, part), { recursive: true });
    }
    const build = (...args) => execFileSync("python3", [join(copy, "bin/build-zip.py"), ...args], { encoding: "utf8" });
    const connector = (zip) => execFileSync("unzip", ["-p", join(copy, "dist", zip), "swiss-shipping-labels/includes/class-connector.php"], { encoding: "utf8" });
    const channel = (zip) => execFileSync("unzip", ["-p", join(copy, "dist", zip), "swiss-shipping-labels/includes/channel.php"], { encoding: "utf8" });

    build("--api-base", "https://woo.app.dev.example.ch/", "--label", "dev");
    for (const name of ["wporg", "woocommerce"]) {
      const zip = `swiss-shipping-labels-${name}-dev.zip`;
      assert.match(connector(zip), /const DEFAULT_API = 'https:\/\/woo\.app\.dev\.example\.ch';/);
      assert.match(channel(zip), new RegExp(`define\\( 'SWISSLABELS_CHANNEL', '${name}' \\);`));
    }

    build();
    assert.match(connector("swiss-shipping-labels-wporg.zip"), /const DEFAULT_API = 'https:\/\/woo\.app\.swiss-shipping-labels\.ch';/);

    for (const bad of ["http://woo.app.dev.example.ch", "https://woo.app.dev.example.ch/path", "not a url"]) {
      assert.throws(() => execFileSync("python3", [join(copy, "bin/build-zip.py"), "--api-base", bad, "--label", "dev"], { stdio: "pipe" }), bad);
    }
    for (const args of [["--api-base", "https://woo.app.dev.example.ch"], ["--label", "dev"], ["--api-base", "https://woo.app.dev.example.ch", "--label", "Dev-1"]]) {
      assert.throws(() => execFileSync("python3", [join(copy, "bin/build-zip.py"), ...args], { stdio: "pipe" }), args.join(" "));
    }
  } finally {
    rmSync(copy, { recursive: true, force: true });
  }
});

test("the workflow uses action versions that run on Node 24, not the deprecated Node 20", () => {
  const uses = [...workflow.matchAll(/uses: ([\w.-]+\/[\w.-]+)@v(\d+)/g)].map(([, name, major]) => [name, Number(major)]);
  const minimum = { "actions/checkout": 5, "actions/setup-node": 5, "shivammathur/setup-php": 2 };
  assert.ok(uses.length >= 4);
  for (const [name, major] of uses) {
    assert.ok(name in minimum, `unknown action ${name}`);
    assert.ok(major >= minimum[name], `${name}@v${major} still runs on Node 20`);
  }
});

test("a release is only made on main after the tests pass, and only once per version", () => {
  assert.match(workflow, /release:\n\s+needs: test\n\s+if: github\.event_name != 'pull_request' && github\.ref == 'refs\/heads\/main'/);
  assert.ok(workflow.includes('gh release view "$TAG"'));
  assert.ok(workflow.includes("if: steps.exists.outputs.released == 'false'"));
  for (const check of ["composer test:coverage", "composer lint", "composer compat", "npm run test:js"]) {
    assert.ok(workflow.includes(check), check);
  }
});
