const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname,'../assets/js/sticky.js'),'utf8');
function player() {
    const classes = new Set();
    const p = {rect:{top:100,bottom:250,width:500,height:150},classes,style:{},dismiss:{hidden:true,addEventListener(_,fn){this.click=fn;}},panel:{getBoundingClientRect:()=>({height:150})}};
    p.classList = {add:k=>classes.add(k),remove:k=>classes.delete(k)};
    p.getBoundingClientRect = ()=>p.rect;
    p.querySelector = selector => selector.includes('dismiss') ? p.dismiss : p.panel;
    return p;
}
test('sticky docks only after scrolling past the anchor, keeps one mounted panel and honors dismissal',()=>{
    const a=player(), b=player(), events={}, pending=[];
    const window={innerHeight:800,addEventListener:(k,fn)=>events[k]=fn,requestAnimationFrame:fn=>(pending.push(fn),pending.length),cancelAnimationFrame:()=>{}};
    vm.runInNewContext(source,{window,document:{readyState:'complete',querySelectorAll:()=>[a,b]}});
    const flush=()=>{while(pending.length)pending.shift()();};
    flush(); assert.equal(a.dismiss.hidden,true);
    a.rect.top=-200;a.rect.bottom=-50;events.scroll();flush();
    assert.equal(a.classes.has('azns-sticky-docked'),true); assert.equal(a.style.minHeight,'150px');
    b.rect.top=-180;b.rect.bottom=-30;events.scroll();flush();
    assert.equal(a.dismiss.hidden,true);assert.equal(b.dismiss.hidden,false);
    b.dismiss.click();flush();assert.equal(b.classes.has('azns-sticky-docked'),false);
    b.rect.top=100;b.rect.bottom=250;events.scroll();flush();
    b.rect.top=-200;b.rect.bottom=-50;events.scroll();flush();
    assert.equal(b.dismiss.hidden,false);
    events.pagehide();assert.equal(b.dismiss.hidden,true);assert.equal(b.style.minHeight,'');
});
