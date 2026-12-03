const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const template = fs.readFileSync('app/Views/dashboard/index.php', 'utf8');

test('dashboard, history, alerts and actuators stay separate across navigation', () => {
    const elements = new Map();
    function element(key, views) {
        if (!elements.has(key)) {
            const classes = new Set();
            elements.set(key, {
                dataset: { views },
                classList: {
                    toggle: (name, force) => force ? classes.add(name) : classes.delete(name),
                    remove: (name) => classes.delete(name),
                    contains: (name) => classes.has(name),
                },
                setAttribute() {},
            });
        }
        return elements.get(key);
    }
    const parts = [...template.matchAll(/<(?:section|p)\b[^>]*class="[^"]*\bdashboard-part\b[^"]*"[^>]*>/g)]
        .map(([tag], i) => element(`part-${i}`, tag.match(/data-views="([^"]+)"/)?.[1]));
    assert.ok(parts.filter((part) => !part.dataset.views).length >= 3);
    for (const view of ['history', 'act', 'alerts']) {
        assert.equal(parts.filter((part) => part.dataset.views === view).length, 1);
    }
    const context = {
        $: element,
        $$: (selector) => selector === '.dashboard-part' ? parts : [],
        window: {}, action() {}, loadUsers() {},
    };
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    function showView(view)'), source.indexOf('\n    $$("button[data-v]")')), context);
    for (const view of ['dash', 'history', 'alerts', 'act', 'reports', 'devices', 'profile', 'settings', 'admin', 'activity', 'operations', 'dash', 'act', 'dash']) {
        context.showView(view);
        for (const part of parts) {
            assert.equal(part.classList.contains('hide'), (part.dataset.views || 'dash') !== view, `section visibility on ${view}`);
        }
        assert.equal(element('#reports-panel').classList.contains('hide'), view !== 'reports');
    }
});
