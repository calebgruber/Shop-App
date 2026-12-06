// Run with node tests/location-creation.js.
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_form.php', 'utf8');
const script = source.match(/<script nonce="[^"]*">([\s\S]*?)<\/script>/)[1];

async function createLocation(canParent, enhanced) {
    let submit;
    const makeSelect = () => {
        const select = { added: [], add(option) { this.added.push(option); }, dispatchEvent() {} };
        if (enhanced) {
            select.tomselect = {
                addOption(option) { select.added.push(option); },
                refreshOptions() {},
                setValue(value) { select.value = value; },
                clear() {},
            };
        }
        return select;
    };
    const project = makeSelect();
    const parent = makeSelect();
    const button = { disabled: false };
    const form = {
        action: '/projects/locations/create',
        addEventListener(event, callback) { if (event === 'submit') submit = callback; },
        querySelector() { return button; },
        setAttribute() {}, removeAttribute() {}, reset() {},
    };
    const error = { classList: { add() {}, remove() {} }, focus() {} };
    const elements = {
        'create-location-form': form,
        'create-location-modal': { addEventListener() {} },
        'create-location-error': error,
        'f_location_id': project,
        'new-location-parent': parent,
        'location-created-status': {},
    };
    vm.runInNewContext(script, {
        document: { getElementById(id) { return elements[id]; } },
        window: { tabler: { Modal: { getOrCreateInstance() { return { hide() {} }; } } } },
        fetch: async () => ({ ok: true, json: async () => ({ location: {
            id: 42, label: 'Venue › Room › Stage', can_parent: canParent,
        } }) }),
        FormData: class {},
        Option: class { constructor(text, value) { this.text = text; this.value = value; } },
        Event: class {},
    });
    await submit({ preventDefault() {} });
    assert.strictEqual(error.textContent, undefined, 'creation succeeds');
    assert.strictEqual(project.added.length, 1, 'created location always joins the project picker');
    assert.strictEqual(project.value, '42', 'created location selected without losing project edits');
    assert.strictEqual(parent.added.length, canParent ? 1 : 0, 'only eligible locations join the parent picker');
    assert.strictEqual(button.disabled, false, 'submit re-enabled');
}

(async () => {
    for (const enhanced of [false, true]) {
        await createLocation(true, enhanced);
        await createLocation(false, enhanced);
    }
    console.log('Location creation picker checks passed (native and enhanced selects)');
})().catch(error => { console.error(error); process.exitCode = 1; });
