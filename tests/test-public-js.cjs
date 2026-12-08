'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const pluginRoot = path.resolve(__dirname, '..');

class FakeElement {
    constructor(tagName) {
        this.style = Object.create(null);
        this.tagName = String(tagName || 'div').toUpperCase();
        this.attributes = Object.create(null);
        this.children = [];
        this.parentNode = null;
        this.listeners = Object.create(null);
        this.hidden = false;
        this.textContent = '';
        this.className = '';
        this.alt = '';
        this.src = '';
        this.width = 0;
        this.height = 0;
        this.drawCalls = [];
        this.context = {
            clearRect() {},
            drawImage: (...args) => this.drawCalls.push(args),
        };
        this.files = [];
    }

    get nextSibling() {
        if (!this.parentNode) {
            return null;
        }
        const siblings = this.parentNode.children;
        return siblings[siblings.indexOf(this) + 1] || null;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
    }

    getAttribute(name) {
        return Object.hasOwn(this.attributes, name) ? this.attributes[name] : null;
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    getContext(type) {
        return this.tagName === 'CANVAS' && type === '2d' ? this.context : null;
    }

    addEventListener(name, callback) {
        this.listeners[name] = callback;
    }

    dispatch(name) {
        if (this.listeners[name]) {
            this.listeners[name].call(this, { target: this });
        }
    }

    appendChild(child) {
        if (child.parentNode) {
            child.parentNode.removeChild(child);
        }
        this.children.push(child);
        child.parentNode = this;
        return child;
    }

    insertBefore(child, reference) {
        if (child.parentNode) {
            child.parentNode.removeChild(child);
        }
        const index = reference ? this.children.indexOf(reference) : -1;
        if (index < 0) {
            this.children.push(child);
        } else {
            this.children.splice(index, 0, child);
        }
        child.parentNode = this;
        return child;
    }

    removeChild(child) {
        const index = this.children.indexOf(child);
        if (index >= 0) {
            this.children.splice(index, 1);
            child.parentNode = null;
        }
        return child;
    }

    remove() {
        if (this.parentNode) {
            this.parentNode.removeChild(this);
        }
    }
}

function runScript(source, globals) {
    vm.runInNewContext(source, globals, { timeout: 1000 });
}

function readPluginScript(name) {
    return fs.readFileSync(path.join(pluginRoot, 'public', name), 'utf8');
}

function createPreviewFixture() {
    const input = new FakeElement('input');
    input.setAttribute('data-mod-preview', 'preview_logo_upload');
    input.setAttribute('data-mod-default-preview', 'preview_logo_saved');
    input.setAttribute('data-mod-status-preview', 'preview_logo_status');

    const savedPreview = new FakeElement('img');
    const canvas = new FakeElement('canvas');
    canvas.setAttribute('data-mod-max-width', '640');
    canvas.setAttribute('data-mod-max-height', '360');
    canvas.hidden = true;
    const status = new FakeElement('div');
    status.hidden = true;

    const elements = {
        preview_logo_saved: savedPreview,
        preview_logo_upload: canvas,
        preview_logo_status: status,
    };
    const documentListeners = Object.create(null);
    const document = {
        readyState: 'loading',
        addEventListener(name, callback) {
            documentListeners[name] = callback;
        },
        querySelector() {
            return null;
        },
        querySelectorAll() {
            return [input];
        },
        getElementById(id) {
            return elements[id] || null;
        },
    };

    return { input, savedPreview, canvas, status, document, documentListeners };
}

async function flushPromises() {
    await new Promise((resolve) => setImmediate(resolve));
    await Promise.resolve();
}

test('theme logo sections toggle using the hook-loaded external JavaScript', () => {
    const selector = new FakeElement('select');
    selector.value = '0';
    const themeSection = new FakeElement('div');
    const standardSection = new FakeElement('div');
    const documentListeners = Object.create(null);

    const document = {
        readyState: 'loading',
        addEventListener(name, callback) {
            documentListeners[name] = callback;
        },
        querySelectorAll() {
            return [];
        },
        querySelector(query) {
            assert.equal(query, "select[name='use_theme_logos']");
            return selector;
        },
        getElementById(id) {
            if (id === 'theme-logos-section') return themeSection;
            if (id === 'default-logos-section') return standardSection;
            return null;
        },
    };

    runScript(readPluginScript('uibranding.js'), { document });
    documentListeners.DOMContentLoaded();

    assert.equal(themeSection.style.display, 'none');
    assert.equal(standardSection.style.display, '');

    selector.value = '1';
    selector.dispatch('change');
    assert.equal(themeSection.style.display, '');
    assert.equal(standardSection.style.display, 'none');

    selector.value = '0';
    selector.dispatch('change');
    assert.equal(themeSection.style.display, 'none');
    assert.equal(standardSection.style.display, '');
});

test('GLPI 12.0.0 compatibility uses a hook-loaded script rather than csp_nonce in Twig', () => {
    const template = fs.readFileSync(path.join(pluginRoot, 'templates', 'uibranding.html.twig'), 'utf8');
    const hooks = fs.readFileSync(path.join(pluginRoot, 'src', 'BrandingHooks.php'), 'utf8');

    assert.doesNotMatch(template, /<script\b|csp_nonce\s*\(/i);
    assert.match(hooks, /Hooks::ADD_JAVASCRIPT/);
    assert.match(hooks, /normalizePluginRoutePath/);
    assert.ok(hooks.includes("$canonicalMarker = '/plugins/mod/';"));
    assert.ok(hooks.includes("str_starts_with($path, $marketplacePrefix . '/')"));
    assert.ok(fs.existsSync(path.join(pluginRoot, 'tests', 'test-branding-route.php')));

    assert.match(hooks, /\$javascript\[\] = 'uibranding\.js'/);
    assert.ok(fs.existsSync(path.join(pluginRoot, 'public', 'uibranding.js')));
});


test('saved previews remain visible and selected images are rendered on canvas', async () => {
    const fixture = createPreviewFixture();
    let closeCount = 0;

    runScript(readPluginScript('uibranding.js'), {
        document: fixture.document,
        createImageBitmap(file) {
            assert.equal(file.name, 'new-logo.png');
            return Promise.resolve({
                width: 1280,
                height: 640,
                close() {
                    closeCount += 1;
                },
            });
        },
    });
    fixture.documentListeners.DOMContentLoaded();

    assert.equal(fixture.savedPreview.hidden, false);
    assert.equal(fixture.canvas.hidden, true);

    fixture.input.files = [{ name: 'new-logo.png' }];
    fixture.input.dispatch('change');
    await flushPromises();

    assert.equal(fixture.canvas.hidden, false);
    assert.equal(fixture.canvas.width, 640);
    assert.equal(fixture.canvas.height, 320);
    assert.equal(fixture.canvas.getAttribute('aria-label'), 'new-logo.png');
    assert.equal(fixture.canvas.drawCalls.length, 1);
    assert.equal(fixture.savedPreview.hidden, true);
    assert.equal(fixture.status.hidden, true);
    assert.equal(closeCount, 1);
});

test('unsupported images use literal filename text and keep the saved preview visible', () => {
    const fixture = createPreviewFixture();
    const hostileFilename = '<img src=x onerror=alert(1)> & "quoted".ico';

    runScript(readPluginScript('uibranding.js'), { document: fixture.document });
    fixture.documentListeners.DOMContentLoaded();

    fixture.input.files = [{ name: hostileFilename }];
    fixture.input.dispatch('change');

    assert.equal(fixture.canvas.hidden, true);
    assert.equal(fixture.status.hidden, false);
    assert.equal(fixture.status.textContent, hostileFilename);
    assert.equal(fixture.savedPreview.hidden, false);
    assert.equal(fixture.status.children.length, 0);
});

test('saved preview is restored when a later selected image cannot be decoded', async () => {
    const fixture = createPreviewFixture();

    runScript(readPluginScript('uibranding.js'), {
        document: fixture.document,
        createImageBitmap(file) {
            if (file.name === 'broken.ico') {
                return Promise.reject(new Error('Unsupported icon payload'));
            }
            return Promise.resolve({
                width: 320,
                height: 180,
                close() {},
            });
        },
    });
    fixture.documentListeners.DOMContentLoaded();

    fixture.input.files = [{ name: 'first.png' }];
    fixture.input.dispatch('change');
    await flushPromises();
    assert.equal(fixture.savedPreview.hidden, true);

    fixture.input.files = [{ name: 'broken.ico' }];
    fixture.input.dispatch('change');
    await flushPromises();

    assert.equal(fixture.savedPreview.hidden, false);
    assert.equal(fixture.canvas.hidden, true);
    assert.equal(fixture.status.hidden, false);
    assert.equal(fixture.status.textContent, 'broken.ico');
});

test('clearing a selected upload restores the saved preview and clears the canvas', async () => {
    const fixture = createPreviewFixture();

    runScript(readPluginScript('uibranding.js'), {
        document: fixture.document,
        createImageBitmap() {
            return Promise.resolve({
                width: 320,
                height: 180,
                close() {},
            });
        },
    });
    fixture.documentListeners.DOMContentLoaded();

    fixture.input.files = [{ name: 'replacement.png' }];
    fixture.input.dispatch('change');
    await flushPromises();
    assert.equal(fixture.savedPreview.hidden, true);

    fixture.input.files = [];
    fixture.input.dispatch('change');

    assert.equal(fixture.savedPreview.hidden, false);
    assert.equal(fixture.canvas.hidden, true);
    assert.equal(fixture.canvas.width, 0);
    assert.equal(fixture.canvas.height, 0);
    assert.equal(fixture.canvas.getAttribute('aria-label'), null);
    assert.equal(fixture.status.hidden, true);
    assert.equal(fixture.status.textContent, '');
});

test('preview script does not create DOM URL sinks or interpret filenames as markup', () => {
    const source = readPluginScript('uibranding.js');

    assert.doesNotMatch(source, /createObjectURL|revokeObjectURL|\bURL\b/);
    assert.doesNotMatch(source, /createElement\s*\(/);
    assert.doesNotMatch(source, /\.(?:src|href)\s*=/);
    assert.doesNotMatch(source, /setAttribute\s*\(\s*['"](?:src|href)['"]/i);
    assert.doesNotMatch(source, /innerHTML|outerHTML|insertAdjacentHTML/i);
    assert.match(source, /drawImage\s*\(/);
    assert.match(source, /textContent\s*=/);
});

test('public preview script never creates elements or assigns src/href', () => {
    const source = readPluginScript('uibranding.js');
    assert.doesNotMatch(source, /createElement\s*\(/);
    assert.doesNotMatch(source, /\.(?:src|href)\s*=/);
    assert.doesNotMatch(source, /setAttribute\s*\(\s*['"](?:src|href)['"]/i);
    assert.doesNotMatch(source, /innerHTML|outerHTML|insertAdjacentHTML/i);
});

test('favicon script does not create URL-bearing DOM elements or copy href values', () => {
    const source = readPluginScript('favicon.js');
    assert.doesNotMatch(source, /createElement\s*\(/);
    assert.doesNotMatch(source, /\.(?:src|href)\s*=/);
    assert.doesNotMatch(source, /setAttribute\s*\(\s*['"]href['"]/i);
    assert.doesNotMatch(source, /innerHTML|outerHTML|insertAdjacentHTML/i);
});

test('saved image previews remain in the configuration template', () => {
    const template = fs.readFileSync(path.join(pluginRoot, 'templates', 'uibranding.html.twig'), 'utf8');

    assert.match(template, /<img id="preview_background"[\s\S]*?src="\{\{ preview_url \}\}\/background\?v=\{\{ preview_versions\.background \}\}"/);
    assert.match(template, /<img id="preview_favicon"[\s\S]*?src="\{\{ preview_url \}\}\/favicon\?v=\{\{ preview_versions\.favicon \}\}"/);
    assert.equal((template.match(/<img id="preview_\{\{ logo\.name \}\}"/g) || []).length, 2);
    assert.equal((template.match(/(?<!-)src="\{\{ preview_url \}\}\/\{\{ logo\.name \}\}\?v=\{\{ preview_versions\[logo\.name\] \}\}"/g) || []).length, 2);
    assert.equal((template.match(/data-mod-default-src="\{\{ preview_url \}\}\/\{\{ logo\.name \}\}\?v=\{\{ preview_versions\[logo\.name\] \}\}"/g) || []).length, 2);
    assert.ok(template.includes('data-mod-default-preview="preview_{{ logo.name }}"'));
});

test('preview containers remain hidden when no file is selected', () => {
    const template = fs.readFileSync(path.join(pluginRoot, 'templates', 'uibranding.html.twig'), 'utf8');

    assert.match(
        template,
        /\.mod-preview-image\[hidden\],\s*\.mod-preview-canvas\[hidden\],\s*\.mod-preview-status\[hidden\]\s*\{\s*display:\s*none\s*!important;/s
    );
});

test('release workflow publishes the final installation ZIP as a direct unwrapped file', () => {
    const workflow = fs.readFileSync(path.resolve(pluginRoot, '.github', 'workflows', 'ci.yml'), 'utf8');
    const xml = fs.readFileSync(path.join(pluginRoot, 'mod.xml'), 'utf8');
    const version = xml.match(/<version>([^<]+)<\/version>/)?.[1];
    const packageStart = workflow.indexOf('  package:');
    const releaseStart = workflow.indexOf('  release:');
    const packageJob = workflow.slice(packageStart, releaseStart);
    const releaseJob = workflow.slice(releaseStart);

    assert.match(version || '', /^\d+\.\d+\.\d+$/);
    assert.match(workflow, /tags:\s*\n\s*- "12\.0\.\*"/);
    assert.ok(packageJob.includes('needs: validate'));
    assert.ok(packageJob.includes('outputs:'));
    assert.ok(packageJob.includes('Build and validate the final installation ZIP'));
    assert.ok(packageJob.includes('archive_name='));
    assert.ok(packageJob.includes('sha256='));
    assert.ok(workflow.includes('Verify reproducible installation ZIP'));
    assert.ok(workflow.includes('cmp --silent "$first" "$second"'));
    assert.ok(workflow.includes('Test GLPI plugin route normalization'));

    assert.ok(packageJob.includes('Upload final installable ZIP as a direct file'));
    assert.ok(packageJob.includes('path: $' + '{{ runner.temp }}/final-artifact/mod-*.zip'));
    assert.ok(packageJob.includes('archive: false'));
    assert.ok(packageJob.includes('Upload SHA-256 checksum as a direct file'));
    assert.ok(packageJob.includes('mod-*.zip.sha256'));
    assert.ok(packageJob.includes('steps.upload-deliverable.outputs.artifact-url'));
    assert.ok(packageJob.includes('steps.upload-checksum.outputs.artifact-url'));
    assert.ok(packageJob.includes('direct file upload (archive: false)'));
    assert.doesNotMatch(packageJob, /ui-branding-installation-zip/);

    assert.ok(releaseJob.includes('needs: [validate, package]'));
    assert.ok(releaseJob.includes('name: $' + '{{ needs.package.outputs.archive_name }}'));
    assert.ok(releaseJob.includes('skip-decompress: true'));
    assert.ok(releaseJob.includes('EXPECTED_SHA256: $' + '{{ needs.package.outputs.sha256 }}'));
    assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.archive_name }}'));
    assert.ok(releaseJob.includes('skip-decompress: true'));
    assert.ok(releaseJob.includes('EXPECTED_SHA256:     assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.sha256 }}'));
    assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.archive_name }}'));
    assert.ok(releaseJob.includes('skip-decompress: true'));
    assert.ok(releaseJob.includes('EXPECTED_SHA256:     assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.archive_name }}'));
    assert.ok(releaseJob.includes('skip-decompress: true'));
    assert.ok(releaseJob.includes('EXPECTED_SHA256:     assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.sha256 }}'));
    assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.sha256 }}'));
    assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.archive_name }}'));
    assert.ok(releaseJob.includes('skip-decompress: true'));
    assert.ok(releaseJob.includes('EXPECTED_SHA256:     assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
 + '{{ needs.package.outputs.sha256 }}'));
    assert.ok(releaseJob.includes('Downloaded ZIP does not match the final package built by the package job.'));
    assert.ok(releaseJob.includes('actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'));
    assert.doesNotMatch(releaseJob, /ui-branding-installation-zip/);
    assert.ok(releaseJob.includes('gh release upload'));
    assert.ok(releaseJob.includes('gh release upload "$PLUGIN_VERSION" "$upload_path"'));
    assert.ok(releaseJob.includes('cp -- "$archive" "$upload_path"'));
    assert.ok(releaseJob.includes('GITHUB_RUN_ATTEMPT'));
    assert.doesNotMatch(releaseJob, /--asset-name/);
    assert.ok(releaseJob.includes('gh release download "$PLUGIN_VERSION"'));
    assert.ok(releaseJob.includes('uploaded_sha256'));
    assert.ok(releaseJob.includes('--method PATCH'));
    assert.ok(releaseJob.includes('backup_asset'));
    assert.ok(releaseJob.includes('releases/$release_id/assets'));
    assert.ok(releaseJob.includes('UI_BRANDING_STAGING_TESTED_SHA256'));
    assert.ok(releaseJob.includes('temporary asset'));
    assert.ok(releaseJob.includes('restore the previous stable asset'));
    assert.doesNotMatch(releaseJob, /--clobber/);
    assert.doesNotMatch(workflow, /ui-branding-release/);
    assert.doesNotMatch(workflow, /Build release ZIP/);
    assert.doesNotMatch(workflow, /12\.0\.4/);
});

test('favicon logic reuses the trusted server-rendered link and removes native duplicates', () => {
    const head = new FakeElement('head');
    const custom = new FakeElement('link');
    custom.setAttribute('rel', 'icon');
    custom.setAttribute('data-mod-favicon', '1');
    custom.setAttribute('href', '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    const native = new FakeElement('link');
    native.setAttribute('rel', 'icon');
    const shortcut = new FakeElement('link');
    shortcut.setAttribute('rel', 'shortcut icon');
    const stylesheet = new FakeElement('link');
    stylesheet.setAttribute('rel', 'stylesheet');

    head.appendChild(custom);
    head.appendChild(native);
    head.appendChild(shortcut);
    head.appendChild(stylesheet);

    const document = {
        readyState: 'complete',
        head,
        querySelector(selector) {
            assert.equal(selector, 'link[data-mod-favicon]');
            return custom;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'link[rel~="icon"], link[rel="shortcut icon"]');
            return [custom, native, shortcut];
        },
        createElement() {
            assert.fail('favicon script must reuse the server-rendered link');
        },
    };

    runScript(readPluginScript('favicon.js'), { document });

    assert.equal(custom.parentNode, head);
    assert.deepEqual(head.children, [stylesheet, custom]);
    assert.equal(custom.getAttribute('href'), '/plugins/mod/UIBranding/Asset/favicon?v=trusted');
    assert.equal(custom.getAttribute('rel'), 'icon');
});
