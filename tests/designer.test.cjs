const assert = require("node:assert/strict");
const test = require("node:test");
const path = require("node:path");
require("../assets/qr-encoder.js");
const {contrast, logoArea, renderSvg} = require("../assets/designer.js");
const payloads = [
    "https://qr.example.com/go/christmas/",
    "https://qr.example.com/?kqr=christmas",
    "https://qr.example.com/go/" + "a".repeat(80) + "/"
];
const logo = {data:"data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aAMkAAAAASUVORK5CYII=",width:1,height:1};
test("dark-on-light contrast and invalid colors", () => {
    assert.equal(contrast("#000000","#ffffff"),21);
    assert.ok(contrast("#12334b","#ffffff")>4.5);
    assert.ok(contrast("#ffffff","#000000")<4.5);
    assert.equal(contrast("evil","#ffffff"),0);
});
test("matrix integrity, structural modules, and quiet zone", () => {
    for (const payload of payloads) {
        const m=KQRMatrix(payload);
        assert.ok(m.size>=21 && (m.size-17)%4===0);
        assert.equal(m.modules.length,m.size);
        assert.ok(m.modules.every(r=>r.length===m.size && r.every(v=>typeof v==="boolean")));
        assert.ok(m.fixed[0][0] && m.fixed[6][6] && m.fixed[6][10]);
        const area=logoArea(m);
        assert.ok(area);
        for(let y=area.y;y<area.y+area.side;y++) for(let x=area.x;x<area.x+area.side;x++) assert.equal(m.fixed[y][x],false);
        for(const style of ["square","rounded","dots"]) {
            const r=renderSvg(m,{fg:"#12334b",bg:"#ffffff",style,logo});
            assert.equal(r.width,m.size+8);
            assert.match(r.svg,/xlink:href="data:image\/png;base64,/);
            assert.match(r.svg,/<\/svg>$/);
        }
    }
});
test("unsafe design inputs rejected", () => {
    const m=KQRMatrix(payloads[0]);
    assert.throws(()=>renderSvg(m,{fg:"#eeeeee",bg:"#ffffff",style:"square"}));
    assert.throws(()=>renderSvg(m,{fg:"#12334b",bg:"#ffffff",style:"bad"}));
    assert.throws(()=>renderSvg(m,{fg:"#12334b",bg:"#ffffff",style:"square",logo:{...logo,data:"https://evil.example/"}}));
});
