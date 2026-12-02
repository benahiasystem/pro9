const assert = require('node:assert/strict');
const test = require('node:test');

function control(attributes = {}) {
    return Object.assign(new EventTarget(), {
        getAttribute: name => attributes[name],
        setAttribute: (name, value) => { attributes[name] = value; },
        focus() { this.focused = true; },
        click() { this.dispatchEvent(new Event('click')); }
    });
}

async function setup() {
    const { setupMobilePanels } = await import('../../resources/js/tenant/mobile-panels.mjs');
    const classes = new Set(['tenant-app-layout', 'sidebar-left-collapsed']);
    const panels = Object.fromEntries(['modules', 'account'].map(name => {
        const trigger = control({ 'aria-controls': name });
        trigger.dataset = { mobilePanel: name };
        const close = control();
        return [name, { trigger, close, content: {
            querySelector: () => close,
            contains: target => target === close
        } }];
    }));
    const document = Object.assign(new EventTarget(), {
        documentElement: { classList: {
            contains: name => classes.has(name),
            toggle: (name, active) => active ? classes.add(name) : classes.delete(name)
        } },
        querySelectorAll: () => Object.values(panels).map(panel => panel.trigger),
        getElementById: id => panels[id].content
    });
    const mobile = Object.assign(new EventTarget(), { matches: true });
    setupMobilePanels(document, mobile);
    return { classes, panels, mobile, document };
}

test('the mobile panels open exclusively and restore focus when closed', async () => {
    const { classes, panels: { modules, account } } = await setup();
    assert.equal(modules.content.inert, true);
    modules.trigger.click();
    assert.equal(modules.trigger.getAttribute('aria-expanded'), 'true');
    assert.equal(modules.close.focused, true);
    assert.ok(classes.has('sidebar-left-opened'));

    account.trigger.click();
    assert.ok(!classes.has('sidebar-left-opened'));
    assert.ok(classes.has('options-user-mobile-opened'));
    assert.equal(modules.content.inert, true);
    assert.equal(account.content.inert, false);

    account.close.click();
    assert.ok(!classes.has('options-user-mobile-opened'));
    assert.equal(account.trigger.getAttribute('aria-expanded'), 'false');
    assert.equal(account.trigger.focused, true);
});

test('Escape closes the active panel and resizing preserves desktop sidebar preferences', async () => {
    const { classes, panels: { modules }, mobile, document } = await setup();
    modules.trigger.click();
    const escape = new Event('keydown', { cancelable: true });
    Object.defineProperties(escape, {
        key: { value: 'Escape' },
        target: { value: modules.close }
    });
    document.dispatchEvent(escape);
    assert.ok(escape.defaultPrevented);
    assert.ok(!classes.has('sidebar-left-opened'));

    modules.trigger.click();
    mobile.matches = false;
    mobile.dispatchEvent(new Event('change'));
    assert.ok(!classes.has('sidebar-left-opened'));
    assert.equal(modules.content.inert, false);
    modules.trigger.click();
    assert.ok(!classes.has('sidebar-left-opened'));
    assert.ok(classes.has('sidebar-left-collapsed'));
});
