// Run with "php tools/test-renderer.php --json | node tools/test-navigator.js".
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const { script, up, down, otherUp, otherDown, full } = JSON.parse(fs.readFileSync(0, 'utf8'));
const requests = [];

class Request {
    open(method, url) { this.url = url; }
    send() { requests.push(this); }
    respond(data) {
        this.status = 200;
        this.responseText = JSON.stringify(data);
        this.readyState = 4;
        if (this.onreadystatechange) this.onreadystatechange();
        if (this.onload) this.onload();
    }
}

const events = { addEventListener() {}, removeEventListener() {} };
const ctx = vm.createContext({
    URL, console, XMLHttpRequest: Request,
    window: { ...events, location: { href: 'https://example.test/chart' } },
    document: { ...events, getElementById() { return null; } },
});
vm.runInContext(fs.readFileSync(__dirname + '/../resources/js/navigator.js', 'utf8'), ctx);
ctx.wtpInitCSSColors = () => {};

function profile() {
    assert.equal(requests.length, 0);
    vm.runInContext(script, ctx);
    return ctx.spNavController;
}

function checkMerged(nav) {
    assert.equal(nav.nodeMap.n0.person.xref, 'R');
    assert.equal(nav.findVisualRoot(), up.rootId);
    assert.equal(nav.nodeMap[down.childRootIds[0]].person.xref, 'C');
    assert.equal(nav._expansionHistory.length, 2);
    assert.equal(Object.keys(nav.nodeMap).length, 5);
    assert.equal(Object.keys(nav.edgeMap).length, 4);
    nav.layoutTree();
    for (const id of Object.keys(nav.nodeMap)) {
        assert.ok(Number.isFinite(nav.layoutMap[id].x));
        assert.ok(Number.isFinite(nav.layoutMap[id].y));
    }
}

for (const reverse of [false, true]) {
    const nav = profile();
    for (let i = 0; i < 2; i++) {
        nav.expandAncestorInPlace('n0', 'F1', 'R', 0);
        nav.expandLazyNode('n1');
    }
    if (reverse) requests.reverse();
    while (requests.length) {
        const req = requests.shift();
        const first = requests.length > 1;
        req.respond(req.url.includes('dir=down') ? (first ? down : otherDown) : (first ? up : otherUp));
    }
    checkMerged(nav);
    const link = nav._buildStateUrl();
    assert.equal(link.searchParams.get('anc'), 'F1.R.0');
    assert.equal(link.searchParams.get('exp'), 'F2.R.down');

    ctx.window.location.href = link.href;
    const shared = profile();
    requests.shift().respond(down);
    requests.shift().respond(up);
    checkMerged(shared);

    const other = profile();
    const stale = requests.shift();
    other.navigateTo('R');
    requests.shift().respond(full);
    stale.respond(down);
    assert.equal(other._expansionHistory.length, 0);
    assert.equal(Object.keys(other.nodeMap).length, full.nodes.length);
    ctx.window.location.href = 'https://example.test/chart';
}

// A branch can be requested while navigation is pending. The next view also uses n0.
const switching = profile();
switching.navigateTo('P');
switching.expandAncestorInPlace('n0', 'F1', 'R', 0);
requests.shift().respond({ rootId: 'n0', nodes: [{ ...up.nodes[0], id: 'n0' }], edges: [] });
requests.shift().respond(up);
assert.equal(switching.nodeMap.n0.person.xref, 'P');
assert.equal(Object.keys(switching.nodeMap).length, 1);
assert.equal(switching._expansionHistory.length, 0);

const empty = profile();
empty.expandLazyNode('n1');
requests.shift().respond({ nodes: [], edges: [], childRootIds: [] });
assert.equal(Object.keys(empty.nodeMap).length, 1);
assert.equal(Object.keys(empty.edgeMap).length, 0);
assert.equal(empty._expansionHistory.length, 0);
console.log('Passed: parallel responses, duplicate clicks, layout, share replay, stale and empty results.');
