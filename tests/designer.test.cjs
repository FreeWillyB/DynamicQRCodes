const assert = require("node:assert/strict");
const test = require("node:test");
require("../assets/qr-encoder.js");
const {contrast, logoArea, findSafePlacement, selectLogoMatrix, renderSvg} = require("../assets/designer.js");
const payloads = [
    "https://qr.example.com/go/christmas/",
    "https://qr.example.com/?kqr=christmas",
    "https://qr.example.com/go/" + "a".repeat(36) + "/",
    "https://qr.example.com/go/" + "a".repeat(80) + "/"
];
const logo = {data:"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAMkAAAAASUVORK5CYII=",width:1,height:1};
const centered = {size:18,x:0,y:0};
function assertSafe(m, area) {
    assert.ok(area);
    assert.ok(area.x >= 0 && area.y >= 0 && area.x + area.side <= m.size && area.y + area.side <= m.size);
    for (let y=area.y;y<area.y+area.side;y++) for (let x=area.x;x<area.x+area.side;x++) assert.equal(m.fixed[y][x],false);
}
test("dark-on-light contrast and invalid colors", () => {
    assert.equal(contrast("#000000","#ffffff"),21);
    assert.ok(contrast("#12334b","#ffffff")>4.5);
    assert.ok(contrast("#ffffff","#000000")<4.5);
    assert.equal(contrast("evil","#ffffff"),0);
});
test("default logo is exactly centered, including exported image center", () => {
    const m=KQRMatrix(payloads[0]);
    const area=logoArea(m);
    assertSafe(m,area);
    assert.equal(area.x + area.side/2,m.size/2);
    assert.equal(area.y + area.side/2,m.size/2);
    const result=renderSvg(m,{fg:"#12334b",bg:"#ffffff",style:"rounded",logo});
    assert.deepEqual(result.area,area);
});
test("logo size and offsets are reflected in exact placement", () => {
    const m=KQRMatrix(payloads[0]);
    const small=logoArea(m,{size:8,x:0,y:0}), large=logoArea(m,{size:22,x:0,y:0});
    assertSafe(m,small); assertSafe(m,large);
    assert.ok(large.side > small.side);
    const shifted=logoArea(m,{size:12,x:15,y:-15});
    assertSafe(m,shifted);
    assert.ok(shifted.x + shifted.side/2 > m.size/2);
    assert.ok(shifted.y + shifted.side/2 < m.size/2);
});
test("adaptive QR keeps the logo exactly centered despite alignment conflicts", () => {
    for (const payload of payloads.slice(2)) {
        const base=KQRMatrix(payload);
        const c=(base.size-1)/2;
        assert.ok(base.fixed[c][c]);
        assert.equal(logoArea(base,centered),null);
        for (const size of [8,18,22]) {
            const d=selectLogoMatrix(payload,base,{size,x:0,y:0});
            assert.ok(d.expanded);
            assert.equal(d.layout.size,size);
            assert.equal(d.integrated,false);
            const r=renderSvg(d.matrix,{fg:"#12334b",bg:"#ffffff",style:"rounded",logo,layout:d.layout});
            assertSafe(d.matrix,r.area);
            assert.equal(r.area.x+r.area.side/2,d.matrix.size/2);
            assert.equal(r.area.y+r.area.side/2,d.matrix.size/2);
            assert.deepEqual(KQRStructure(d.matrix.version).fixed,d.matrix.fixed);
        }
    }
});
test("compact format integrates both light and dark alignment modules above the centered image", () => {
    const payload=payloads[2],base=KQRMatrix(payload);
    const d=selectLogoMatrix(payload,base,{size:22,x:0,y:0},"compact");
    assert.equal(d.matrix,base); assert.ok(d.integrated);
    const r=renderSvg(d.matrix,{fg:"#12334b",bg:"#ffffff",style:"dots",logo,layout:d.layout,integrated:true});
    assert.equal(r.area.x+r.area.side/2,base.size/2);
    assert.equal(r.area.y+r.area.side/2,base.size/2);
    const overlay=r.svg.split('</svg>')[0].split('xlink:href=')[1];
    assert.match(overlay,/<path fill="#ffffff" d="M/);
    assert.match(overlay,/<path fill="#12334b" d="M/);
    assert.throws(()=>renderSvg(base,{fg:"#12334b",bg:"#ffffff",style:"square",logo,layout:{size:22,x:5,y:0},integrated:true}));
});
test("very dense matrices still keep image centered", () => {
    const payload="https://example.com/go/"+"a".repeat(1150)+"/";
    const base=KQRMatrix(payload);
    const d=selectLogoMatrix(payload,base,centered);
    const r=renderSvg(d.matrix,{fg:"#000000",bg:"#ffffff",style:"dots",logo,layout:d.layout,integrated:d.integrated});
    assert.equal(r.area.x+r.area.side/2,d.matrix.size/2);
    assert.equal(r.area.y+r.area.side/2,d.matrix.size/2);
});
test("explicit custom placement still protects essential modules", () => {
    const payload=payloads[2],base=KQRMatrix(payload);
    assert.equal(selectLogoMatrix(payload,base,{size:18,x:1,y:1}),null);
    const safe=findSafePlacement(base,centered);
    assertSafe(base,logoArea(base,safe));
    assert.ok(safe.x!==0 || safe.y!==0);
});
test("matrix integrity, structural modules and quiet zone across styles and logo sizes", () => {
    for (const payload of payloads) {
        const m=KQRMatrix(payload);
        assert.ok(m.size>=21 && (m.size-17)%4===0);
        assert.equal(m.modules.length,m.size);
        assert.ok(m.modules.every(r=>r.length===m.size && r.every(v=>typeof v==="boolean")));
        assert.ok(m.fixed[0][0] && m.fixed[6][6] && m.fixed[6][10]);
        for (const size of [8,18,22]) {
            const layout=findSafePlacement(m,{size,x:0,y:0});
            assert.ok(layout);
            assertSafe(m,logoArea(m,layout));
            for (const style of ["square","rounded","dots"]) {
                const r=renderSvg(m,{fg:"#12334b",bg:"#ffffff",style,logo,layout});
                assert.equal(r.width,m.size+8);
                assert.match(r.svg,/xlink:href="data:image\/png;base64,/);
                assert.match(r.svg,/<\/svg>$/);
            }
        }
    }
});
test("unsafe design inputs rejected", () => {
    const m=KQRMatrix(payloads[0]);
    assert.throws(()=>renderSvg(m,{fg:"#eeeeee",bg:"#ffffff",style:"square"}));
    assert.throws(()=>renderSvg(m,{fg:"#12334b",bg:"#ffffff",style:"bad"}));
    assert.throws(()=>renderSvg(m,{fg:"#12334b",bg:"#ffffff",style:"square",logo:{...logo,data:"https://evil.example/"}}));
    for (const layout of [{size:23,x:0,y:0},{size:7,x:0,y:0},{size:18,x:26,y:0},{size:18,x:0,y:-26},{size:18.5,x:0,y:0}]) {
        assert.throws(()=>logoArea(m,layout));
    }
});
