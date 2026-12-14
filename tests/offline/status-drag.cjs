const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), vm = require('node:vm');
const source = fs.readFileSync('public/js/offline-handler.js', 'utf8');
const helper = source.slice(source.indexOf('    function makeStatusMovable('), source.indexOf('    async function render()'));

function setup(saved) {
    const handlers = {}, stored = new Map(), classes = new Set(), captures = new Set();
    if (saved !== undefined) stored.set('offline-status-position', saved);
    const badge = {style: {}, width: 380, height: 180,
        classList: {add: name => classes.add(name), remove: name => classes.delete(name)},
        getBoundingClientRect() {return {width: this.width, height: this.height, left: parseFloat(this.style.left ?? '600'), top: parseFloat(this.style.top ?? '500')};}};
    const header = {setAttribute() {}, closest: () => null,
        addEventListener: (name, callback) => {handlers[name] = callback;},
        setPointerCapture: id => captures.add(id), hasPointerCapture: id => captures.has(id), releasePointerCapture: id => captures.delete(id)};
    const window = {innerWidth: 1000, innerHeight: 800, addEventListener: (name, callback) => {handlers[name] = callback;}};
    const context = {window, sessionStorage: {getItem: key => stored.get(key) ?? null, setItem: (key, value) => stored.set(key, value)}};
    vm.runInNewContext(helper + '\nthis.attach = makeStatusMovable;', context);
    const constrain = context.attach(badge, header);
    const event = values => ({pointerId: 1, button: 0, clientX: 610, clientY: 510, target: header, preventDefault() {}, ...values});
    return {handlers, stored, badge, header, classes, captures, window, constrain, event};
}

test('status header drags with pointer capture and remembers the final position', () => {
    const s = setup();
    s.handlers.pointerdown(s.event()); s.handlers.pointermove(s.event({clientX: 110, clientY: 110}));
    assert.equal(s.badge.style.left, '100px'); assert.equal(s.badge.style.top, '100px');
    assert.equal(s.badge.style.right, 'auto'); assert.ok(s.classes.has('is-dragging'));
    s.handlers.pointerup(s.event());
    assert.ok(!s.classes.has('is-dragging')); assert.equal(s.captures.size, 0);
    assert.deepEqual(JSON.parse(s.stored.get('offline-status-position')), {x: 100, y: 100});
});

test('panel remains on screen during dragging, resizing and expansion', () => {
    const s = setup(); s.handlers.pointerdown(s.event());
    s.handlers.pointermove(s.event({clientX: 9999, clientY: 9999}));
    assert.equal(s.badge.style.left, '612px'); assert.equal(s.badge.style.top, '612px');
    s.window.innerWidth = 500; s.badge.height = 400; s.handlers.resize();
    assert.equal(s.badge.style.left, '112px'); assert.equal(s.badge.style.top, '392px');
    s.handlers.pointermove(s.event({clientX: -9999, clientY: -9999}));
    assert.equal(s.badge.style.left, '8px'); assert.equal(s.badge.style.top, '8px');
});

test('minimize button and secondary pointers do not start a drag', () => {
    const s = setup();
    s.handlers.pointerdown(s.event({target: {closest: () => ({tagName: 'BUTTON'})}}));
    s.handlers.pointerdown(s.event({button: 2}));
    s.handlers.pointerdown(s.event({isPrimary: false}));
    assert.equal(s.captures.size, 0); assert.equal(s.classes.size, 0);
});

test('saved position restores safely and keyboard movement is limited to the header', () => {
    const s = setup(JSON.stringify({x: 9999, y: 9999})); s.constrain();
    assert.equal(s.badge.style.left, '612px');
    s.handlers.keydown(s.event({key: 'ArrowLeft', shiftKey: true}));
    assert.equal(s.badge.style.left, '572px');
    s.handlers.keydown(s.event({key: 'ArrowLeft', target: {tagName: 'BUTTON'}}));
    assert.equal(s.badge.style.left, '572px');
    const invalid = setup('{invalid'); invalid.constrain(); assert.deepEqual(invalid.badge.style, {});
});

test('cancelled pointer releases drag state and other pointers cannot move the panel', () => {
    const s = setup(); s.handlers.pointerdown(s.event());
    s.handlers.pointermove(s.event({pointerId: 2, clientX: 1})); assert.deepEqual(s.badge.style, {});
    s.handlers.pointercancel(s.event()); assert.equal(s.captures.size, 0); assert.equal(s.classes.size, 0);
});
