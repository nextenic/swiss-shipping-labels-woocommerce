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
    for (const part of ["bin", "includes", "assets", "languages", "swiss-shipping-labels.php", "uninstall.php", "readme.txt"]) {
      cpSync(join(root, part), join(copy, part), { recursive: true });
    }
    const build = (...args) => execFileSync("python3", [join(copy, "bin/build-zip.py"), ...args], { encoding: "utf8" });
    const folder = (zip) => (zip.endsWith("-dev.zip") ? "swiss-shipping-labels-dev" : "swiss-shipping-labels");
    const connector = (zip) => execFileSync("unzip", ["-p", join(copy, "dist", zip), `${folder(zip)}/includes/class-connector.php`], { encoding: "utf8" });
    const channel = (zip) => execFileSync("unzip", ["-p", join(copy, "dist", zip), `${folder(zip)}/includes/channel.php`], { encoding: "utf8" });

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

test("a --label build is its own plugin: own folder, (DEV) in the name, own options and REST key name", () => {
  const { execFileSync } = require("node:child_process");
  const { mkdtempSync, cpSync, rmSync } = require("node:fs");
  const { tmpdir } = require("node:os");
  const copy = mkdtempSync(join(tmpdir(), "plugin-label-"));
  try {
    for (const part of ["bin", "includes", "assets", "languages", "swiss-shipping-labels.php", "uninstall.php", "readme.txt"]) {
      cpSync(join(root, part), join(copy, part), { recursive: true });
    }
    const unzip = (zip, file) => execFileSync("unzip", ["-p", join(copy, "dist", zip), file], { encoding: "utf8" });
    const list = (zip) => execFileSync("unzip", ["-Z1", join(copy, "dist", zip)], { encoding: "utf8" }).trim().split("\n");

    execFileSync("python3", [join(copy, "bin/build-zip.py"), "--api-base", "https://woo.app.dev.example.ch", "--label", "dev"]);
    const dev = "swiss-shipping-labels-wporg-dev.zip";
    assert.ok(list(dev).every((f) => f.startsWith("swiss-shipping-labels-dev/")));
    assert.match(unzip(dev, "swiss-shipping-labels-dev/swiss-shipping-labels.php"), /Plugin Name: +Labels for Swiss Post \(DEV\)\n/);
    assert.match(unzip(dev, "swiss-shipping-labels-dev/includes/channel.php"), /define\( 'SWISSLABELS_BUILD', 'dev' \);/);
    const connector = unzip(dev, "swiss-shipping-labels-dev/includes/class-connector.php");
    assert.match(connector, /const APP_NAME    = 'Swiss Shipping Labels \(DEV\)';/);
    const keys = [...connector.matchAll(/const [A-Z_]+ += '(swisslabels_[a-z_]+)'/g)].map((m) => m[1]);
    assert.equal(keys.length, 5);
    assert.ok(keys.every((k) => k.startsWith("swisslabels_dev_")), keys.join());

    execFileSync("python3", [join(copy, "bin/build-zip.py")]);
    const prod = "swiss-shipping-labels-wporg.zip";
    assert.ok(list(prod).every((f) => f.startsWith("swiss-shipping-labels/")));
    const languages = ["de_CH", "fr_CH", "it_CH"].flatMap((l) => ["json", "mo"].map((type) => `swiss-shipping-labels/languages/swiss-shipping-labels-${l}.${type}`));
    assert.deepEqual(list(prod).filter((f) => f.includes("/languages/")).sort(), languages, "the compiled translations, not their sources");
    assert.doesNotMatch(unzip(prod, "swiss-shipping-labels/swiss-shipping-labels.php"), /\(DEV\)/);
    assert.match(unzip(prod, "swiss-shipping-labels/includes/channel.php"), /define\( 'SWISSLABELS_BUILD', '' \);/);
    assert.match(unzip(prod, "swiss-shipping-labels/includes/class-connector.php"), /const OPT_SHOP    = 'swisslabels_shop_id';/);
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

test("a release is made on every push to main after the tests pass, replacing one of the same version", () => {
  assert.match(workflow, /release:\n\s+needs: test\n\s+if: github\.event_name != 'pull_request' && github\.ref == 'refs\/heads\/main'/);
  assert.ok(workflow.includes('gh release delete "$TAG" --cleanup-tag --yes'), "a release of the same version is replaced");
  assert.ok(!workflow.includes("released == 'false'"), "publishing is never skipped");
  for (const check of ["composer test:coverage", "composer lint", "composer compat", "npm run test:js"]) {
    assert.ok(workflow.includes(check), check);
  }
});

test("a new version goes to WordPress.org after the release, from the wporg zip, and a published one is never changed", () => {
  const job = workflow.slice(workflow.indexOf("\n  wordpress-org:\n"));
  assert.match(job, /needs: release\n\s+if: needs\.release\.outputs\.publish == 'true'\n[\s\S]*?environment: wordpress-org\n/);
  assert.ok(job.includes("SVN_URL: https://plugins.svn.wordpress.org/swiss-shipping-labels\n"));
  assert.ok(job.includes("unzip -q dist/swiss-shipping-labels-wporg.zip"));
  const steps = ['if [ -d "svn/tags/$VERSION" ]', "exit 0", 'svn copy -q trunk "tags/$VERSION"', "svn commit"].map((text) => job.indexOf(text));
  assert.ok(steps.every((at, i) => at > (i ? steps[i - 1] : 0)), "the check for an existing version comes before the commit");
  assert.ok(job.includes("--password-from-stdin"), "the password is not on the command line");
  assert.equal(workflow.match(/secrets\.SVN_/g).length, 2, "only the publish step sees the login");
});

test("WordPress.org is asked for approval only for a new version, and never published without a reviewer", () => {
  const { spawnSync } = require("node:child_process");
  const { mkdtempSync, writeFileSync, rmSync } = require("node:fs");
  const { tmpdir } = require("node:os");
  const step = workflow.split("- name: Check for a new WordPress.org version")[1].split("run: |\n")[1].split("\n\n")[0].replace(/^ {10}/gm, "");
  const dir = mkdtempSync(join(tmpdir(), "wporg-check-"));
  /** Runs the step with a fake curl (SVN status) and gh (number of reviewer rules, null = no environment). */
  const run = (status, reviewers) => {
    writeFileSync(join(dir, "curl"), `#!/bin/sh\nprintf ${status}`, { mode: 0o755 });
    writeFileSync(join(dir, "gh"), reviewers === null ? "#!/bin/sh\necho '{}'; exit 1" : `#!/bin/sh\necho ${reviewers}`, { mode: 0o755 });
    writeFileSync(join(dir, "output"), "");
    const { status: code } = spawnSync("bash", ["-e", "-c", step], { env: { PATH: `${dir}:${process.env.PATH}`, GITHUB_OUTPUT: join(dir, "output"), GITHUB_REPOSITORY: "o/r", VERSION: "1.0.0" } });
    return [code, readFileSync(join(dir, "output"), "utf8").trim()];
  };
  try {
    assert.deepEqual(run(404, 1), [0, "publish=true"]);
    assert.deepEqual(run(200, 1), [0, ""], "already published");
    assert.deepEqual(run(404, 0), [0, ""], "no reviewer");
    assert.deepEqual(run(404, null), [0, ""], "no environment");
    assert.deepEqual(run(503, 1), [1, ""], "WordPress.org is down");
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test("the WordPress.org page has its icon in both sizes", () => {
  for (const size of [128, 256]) {
    const png = readFileSync(join(root, `.wordpress-org/icon-${size}x${size}.png`));
    assert.deepEqual([png.readUInt32BE(16), png.readUInt32BE(20)], [size, size]);
  }
});
