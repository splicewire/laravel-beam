'use strict';

/*
 * browser-journeys 35, gate A. RecordBrowserBaselinesCommand starts the host's browser runner,
 * `./node_modules/.bin/playwright` (the command pest-plugin-browser runs), with this file in
 * NODE_OPTIONS=--require. Node loads it before the runner's own script, so it sees which script the
 * shim or symlink really launches (process.argv[1]) and follows THAT install's dependency chain to
 * playwright-core, one declared link at a time:
 *
 *   @playwright/test -> playwright -> playwright-core      (or playwright -> playwright-core)
 *
 * Resolving playwright-core straight from @playwright/test is wrong: Node walks up to the project's
 * node_modules and can find an unrelated top-level copy. Each link is resolved from the previous
 * package's own directory. browsers.json is read as a file beside playwright-core's package.json
 * (`./package.json` is an exported path; `./browsers.json` is not).
 *
 * It prints one JSON line and exits before the runner's code runs: no browser and no server start.
 */

const fs = require('fs');
const path = require('path');
const { createRequire } = require('module');

const KEY = 'beam_chromium_probe';

function done(payload) {
    process.stdout.write(JSON.stringify({ [KEY]: payload }) + '\n');
    process.exit(0);
}

function fail(reason, detail) {
    done({ error: reason, detail: String(detail) });
}

function nearestPackageJson(file) {
    let dir = path.dirname(file);

    for (;;) {
        const candidate = path.join(dir, 'package.json');

        if (fs.existsSync(candidate)) {
            return candidate;
        }

        const parent = path.dirname(dir);

        if (parent === dir) {
            return null;
        }

        dir = parent;
    }
}

function resolveFrom(fromPackageJson, request) {
    try {
        return createRequire(fromPackageJson).resolve(request);
    } catch (error) {
        fail('chain-unresolved', `${request} from ${fromPackageJson}: ${error.code || error.message}`);
    }
}

const script = process.argv[1];

if (!script) {
    fail('runner-unrecognized', 'no script in process.argv[1]');
}

let real;

try {
    real = fs.realpathSync(script);
} catch (error) {
    fail('runner-unrecognized', `${script}: ${error.code || error.message}`);
}

const runnerPackageJson = nearestPackageJson(real);

if (runnerPackageJson === null) {
    fail('runner-unrecognized', `no package.json above ${real}`);
}

let runnerName;

try {
    runnerName = JSON.parse(fs.readFileSync(runnerPackageJson, 'utf8')).name;
} catch (error) {
    fail('runner-unrecognized', `${runnerPackageJson}: ${error.message}`);
}

let playwrightPackageJson;

if (runnerName === '@playwright/test') {
    playwrightPackageJson = resolveFrom(runnerPackageJson, 'playwright/package.json');
} else if (runnerName === 'playwright') {
    playwrightPackageJson = runnerPackageJson;
} else {
    fail('runner-unrecognized', `the runner's package is ${JSON.stringify(runnerName)} (${runnerPackageJson})`);
}

const corePackageJson = resolveFrom(playwrightPackageJson, 'playwright-core/package.json');
const registry = path.join(path.dirname(corePackageJson), 'browsers.json');

let browsers;

try {
    browsers = JSON.parse(fs.readFileSync(registry, 'utf8')).browsers;
} catch (error) {
    fail('browsers-json-unreadable', `${registry}: ${error.code || error.message}`);
}

const chromium = Array.isArray(browsers)
    ? browsers.find((browser) => browser && browser.name === 'chromium')
    : undefined;
const revision = chromium ? chromium.revision : undefined;

if (typeof revision !== 'string' && typeof revision !== 'number') {
    fail('browsers-json-unreadable', `${registry}: no chromium revision`);
}

done({ revision: String(revision), runner: runnerName, registry });
