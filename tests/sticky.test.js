const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname,'../assets/js/sticky.js'),'utf8');
test('stream discovery uses public API URL, prefers default mount, rejects mixed content and malformed URLs',()=>{
    const expose = source.slice(0, source.indexOf('    const schedule')) + 'globalThis.streamUrl = streamUrl; globalThis.finiteTime = finiteTime; })();';
    const context = {window:{AZNSPlayer:{}},location:{protocol:'https:'},URL};
    vm.runInNewContext(expose,context);
    const {streamUrl,finiteTime} = context;
    assert.equal(streamUrl({listen_url:'https://radio.test/listen/a', mounts:[{url:'https://radio.test/b'}]}),'https://radio.test/listen/a');
    assert.equal(streamUrl({mounts:[{url:'https://radio.test/b'},{url:'https://radio.test/c',is_default:true}]}),'https://radio.test/c');
    assert.equal(streamUrl({listen_url:'http://radio.test/a',mounts:[null,{url:'https://radio.test/b'}]}),'https://radio.test/b');
    assert.equal(streamUrl({listen_url:'javascript:alert(1)',mounts:{}}),'');
    assert.equal(streamUrl({listen_url:'https://user:secret@radio.test/a'}),'');
    assert.equal(finiteTime(Infinity),0);
});
test('docked controls move independently of audio; nested scroll and reduced motion covered',()=>{
    assert.match(source,/document\.body\.append\(p\.panel\)/);
    assert.doesNotMatch(source,/document\.body\.append\(.*audio/);
    assert.match(source,/capture:true,passive:true/);
    const css = fs.readFileSync(require('node:path').join(__dirname,'../assets/css/front.css'),'utf8');
    assert.match(css,/animation-play-state:paused/);
    assert.match(css,/azns-sticky-playing \.azns-sticky-disc img\{animation-play-state:running/);
    assert.match(css,/prefers-reduced-motion:reduce/);
});

test('player preferences validate volume and retry delay is bounded',()=>{
    const expose = source.slice(0,source.indexOf('    const schedule')) + 'globalThis.volumePreference=volumePreference; globalThis.retryDelay=retryDelay; })();';
    const context={window:{AZNSPlayer:{}},location:{protocol:'https:'},URL};
    vm.runInNewContext(expose,context);
    assert.equal(context.volumePreference(null),1);
    assert.equal(context.volumePreference('0'),0);
    assert.equal(context.volumePreference('0.37'),.37);
    assert.equal(context.volumePreference('4'),1);
    assert.equal(context.volumePreference('invalid'),1);
    assert.equal(context.retryDelay(0),1000);
    assert.equal(context.retryDelay(10),30000);
});
