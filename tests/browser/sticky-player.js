const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.join(__dirname,'../..');
const source = name => fs.readFileSync(path.join(root,name),'utf8');
const fixtures = ['sticky','native'].map(kind=>({native:kind==='native',fixture:fs.readFileSync(process.env.AZNS_HOVER_FIXTURE + '.'+kind,'utf8'),config:fs.readFileSync(process.env.AZNS_HOVER_FIXTURE + '.'+kind+'.config','utf8')}));
const wave = Buffer.alloc(44+8000*2*30);
wave.write('RIFF',0); wave.writeUInt32LE(wave.length-8,4); wave.write('WAVEfmt ',8);
wave.writeUInt32LE(16,16); wave.writeUInt16LE(1,20); wave.writeUInt16LE(1,22);
wave.writeUInt32LE(8000,24); wave.writeUInt32LE(16000,28); wave.writeUInt16LE(2,32);
wave.writeUInt16LE(16,34); wave.write('data',36); wave.writeUInt32LE(wave.length-44,40);
const artwork = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aW2kAAAAASUVORK5CYII=','base64');
(async()=>{
    const browser = await chromium.launch({headless:true,...(process.env.AZNS_CHROMIUM_PATH ? {executablePath:process.env.AZNS_CHROMIUM_PATH,args:['--no-sandbox']} : {})});
    try {
        for (const {native,fixture,config} of fixtures) for (const width of [1280,390,320]) {
            const page = await browser.newPage({viewport:{width,height:700}});
            const issues=[]; page.on('pageerror',err=>issues.push(err.message));
            let streamLoads=0, voteStation='', metadataLoads=0, iframeLoads=0;
            const headers={'access-control-allow-origin':'*'};
            await page.route('**/*',async route=>{
                const url = new URL(route.request().url());
                if (url.hostname === 'wp.example.test' && url.pathname === '/') return route.fulfill({contentType:'text/html',body:'<!doctype html><html><body></body></html>'});
                if (url.pathname.endsWith('/embed')) { iframeLoads++; return route.fulfill({contentType:'text/html',body:'<button>Original public player</button>'}); }
                if (url.pathname.includes('/api/nowplaying/')) {
                    metadataLoads++;
                    const slug=url.pathname.split('/').at(-1);
                    return route.fulfill({json:{station:{listen_url:'https://radio.example.test/stream/'+slug},now_playing:{duration:480,elapsed:130,song:{id:'song-'+slug,title:slug==='test_station'?'Chill-a-Killa (Original Mix)':'Second station track',artist:'Zombie Scream, Faceshifter',art:'https://radio.example.test/art.png'}}},headers});
                }
                if (url.pathname.startsWith('/stream/')) { streamLoads++; return route.fulfill({contentType:'audio/wav',body:wave,headers}); }
                if (url.pathname.endsWith('/art.png')) return route.fulfill({contentType:'image/png',body:artwork});
                if (url.pathname.endsWith('/likes/session')) return route.fulfill({json:{token:'example-token'}});
                if (url.pathname.endsWith('/likes/state')) return route.fulfill({json:{liked:false,can_toggle:true}});
                if (url.pathname.endsWith('/likes/vote')) { voteStation=route.request().postDataJSON().station; return route.fulfill({json:{liked:true,can_toggle:true}}); }
                return route.abort();
            });
            await page.goto('https://wp.example.test/');
            // Transformed/overflowing builder container and nested scroller reproduce the original bug.
            await page.setContent('<style>body{margin:0}'+source('assets/css/front.css')+'</style><div id="scroller" style="height:700px;overflow:auto;transform:translateZ(0);--azns-sticky-accent:#62f9a1"><div style="height:80px"></div>'+fixture+'<div style="height:2200px"></div></div>');
            await page.addScriptTag({content:'window.WebSocket=class {close(){} send(){}};'+config});
            await page.addScriptTag({content:source('assets/js/front.js')});
            await page.addScriptTag({content:source('assets/js/sticky.js')});
            const panel=page.locator('.azns-sticky-panel'), audio=page.locator('audio'), art=panel.locator('img'), heart=panel.locator('.azns-like-button');
            const original=page.locator('.azns-player-embed iframe');
            const inline = page.locator('.azns-native-player');
            const originalSrc=native ? null : await original.getAttribute('src');
            if (!native) {
                await page.frameLocator('.azns-player-embed iframe').getByText('Original public player').waitFor();
                assert.equal(await original.count(),1);
                assert.equal(await original.evaluate(el=>el.getBoundingClientRect().height),150);
            } else {
                assert.equal(await original.count(),0);
                assert.equal(await audio.count(),1);
                await inline.waitFor();
                const inlineBox=await inline.boundingBox();
                assert.ok(inlineBox.height>=132 && inlineBox.height<=160 && inlineBox.width<=width);
                assert.deepEqual(await inline.evaluate(el=>[getComputedStyle(el).backgroundColor,getComputedStyle(el).backgroundImage,getComputedStyle(el,'::before').content]),['rgba(0, 0, 0, 0)','none','none'],'Full-size native card must be genuinely transparent');
                assert.equal(await inline.locator('.azns-native-backdrop').count(),0,'Artwork must not paint the card background');
            }
            await panel.waitFor({state:'hidden'});
            await page.waitForFunction(()=>!document.querySelector('.azns-sticky-play').disabled);
            assert.equal(await panel.locator('.azns-sticky-title').textContent(),'Chill-a-Killa (Original Mix)');
            assert.equal(await metadataLoads,1,'Like and player must share one nowplaying request');
            assert.equal(await panel.evaluate(el=>el.classList.contains('azns-sticky-docked')),false);
            await audio.evaluate(el=>{el.dataset.original='yes'});
            if (native) {
                assert.equal(await inline.locator('.azns-native-title').textContent(),'Chill-a-Killa (Original Mix)');
                const inlinePlay=inline.getByRole('button',{name:'Play radio',exact:true});
                assert.equal(await inlinePlay.evaluate(el=>getComputedStyle(el).color),'rgb(98, 249, 161)');
                assert.equal(await inlinePlay.evaluate(el=>getComputedStyle(el).backgroundColor),'rgba(0, 0, 0, 0)');
                await inlinePlay.click();
                await page.waitForFunction(()=>document.querySelector('.azns-sticky-panel').classList.contains('azns-sticky-playing'));
                await inline.getByRole('slider',{name:'Volume'}).fill('0.5');
            }
            const beforeScroll=iframeLoads, beforeStream=streamLoads, audioSrc=await audio.getAttribute('src');
            await page.locator('#scroller').evaluate(el=>{el.scrollTop=500});
            await page.locator('body > .azns-sticky-docked').waitFor();
            if (!native) assert.equal(await original.getAttribute('src'),originalSrc,'Scroll alone must not change the public iframe');
            assert.equal(iframeLoads,beforeScroll);
            const box=await panel.boundingBox();
            assert.ok(box.x>=-1 && box.x+box.width<=width+1 && box.y>=0 && box.y+box.height<=701,'Dock must stay in viewport');
            if (native) {
                assert.equal(await audio.getAttribute('src'),audioSrc);
                assert.equal(streamLoads,beforeStream,'Native scrolling must not reconnect audio');
                assert.equal(await audio.evaluate(el=>el.paused),false);
                assert.equal(await panel.getByRole('slider',{name:'Volume'}).inputValue(),'0.5');
                await page.mouse.move(0,0);
                await page.waitForFunction(()=>getComputedStyle(document.querySelector('.azns-native-play')).backgroundColor==='rgb(98, 249, 161)' && getComputedStyle(document.querySelector('.azns-sticky-play')).backgroundColor==='rgb(98, 249, 161)');
                const inlineGradient=await inline.locator('.azns-native-progress span').evaluate(el=>getComputedStyle(el).backgroundImage);
                const miniGradient=await panel.locator('.azns-sticky-progress span').evaluate(el=>getComputedStyle(el).backgroundImage);
                assert.equal(inlineGradient,miniGradient,'Progress styling must use one palette');
                for (const position of ['0%','28%','55%','82%','100%']) assert.ok(miniGradient.includes(position),'Missing gradient stop '+position);
                assert.equal(await inline.getByRole('slider',{name:'Volume'}).evaluate(el=>getComputedStyle(el).backgroundImage),await panel.getByRole('slider',{name:'Volume'}).evaluate(el=>getComputedStyle(el).backgroundImage),'Volume fills must match');
                assert.equal(await inline.getByRole('slider',{name:'Volume'}).evaluate(el=>getComputedStyle(el).accentColor),await panel.getByRole('slider',{name:'Volume'}).evaluate(el=>getComputedStyle(el).accentColor));
                await panel.getByRole('button',{name:'Pause radio',exact:true}).click();
                assert.equal(await inline.getByRole('button',{name:'Play radio',exact:true}).count(),1);
            }
            const play=panel.getByRole('button',{name:'Play radio',exact:true});
            await panel.locator('.azns-sticky-icon-play').waitFor();
            await page.mouse.move(0,0);
            await page.waitForFunction(()=>getComputedStyle(document.querySelector('.azns-sticky-play')).color==='rgb(98, 249, 161)' && getComputedStyle(document.querySelector('.azns-sticky-play')).backgroundColor==='rgba(0, 0, 0, 0)');
            assert.equal(await play.evaluate(el=>getComputedStyle(el).color),'rgb(98, 249, 161)');
            assert.equal(await play.evaluate(el=>getComputedStyle(el).backgroundColor),'rgba(0, 0, 0, 0)');
            // Theme rules must not replace the intentional play/pause colors.
            await page.addStyleTag({content:'body button.azns-sticky-play:hover,body button.azns-sticky-play:focus{background:#8f2447!important;color:#8f2447!important;box-shadow:none!important}'});
            await play.hover();
            await page.waitForTimeout(220);
            assert.notEqual(await play.evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(143, 36, 71)');
            await play.click();
            await page.waitForFunction(()=>document.querySelector('.azns-sticky-panel').classList.contains('azns-sticky-playing'));
            if (!native) assert.equal(await original.getAttribute('src'),'about:blank','Explicit native playback suspends public iframe audio');
            assert.equal(await art.evaluate(el=>getComputedStyle(el).animationPlayState),'running');
            await panel.locator('.azns-sticky-icon-pause').waitFor();
            assert.equal(await audio.getAttribute('data-original'),'yes');
            assert.equal(await audio.evaluate(el=>el.paused),false);
            await page.mouse.move(0,0); await page.waitForTimeout(220);
            assert.equal(await panel.getByRole('button',{name:'Pause radio',exact:true}).evaluate(el=>getComputedStyle(el).backgroundColor),'rgb(98, 249, 161)');
            assert.equal(await panel.evaluate(el=>getComputedStyle(el).getPropertyValue('--sp-accent').trim()),'#62f9a1');
            assert.match(await panel.locator('.azns-sticky-progress span').evaluate(el=>getComputedStyle(el).backgroundImage),/linear-gradient/);
            await panel.getByRole('slider',{name:'Volume'}).fill('0.37');
            assert.equal(await audio.evaluate(el=>el.volume),.37);
            await panel.getByRole('combobox',{name:'Radio station'}).selectOption('other_station');
            await page.waitForFunction(()=>document.querySelector('audio').src.endsWith('/other_station') && document.querySelector('.azns-sticky-panel').classList.contains('azns-sticky-playing'));
            assert.equal(await panel.locator('.azns-sticky-title').textContent(),'Second station track');
            await heart.click(); await page.waitForFunction(()=>document.querySelector('.azns-sticky-like button').getAttribute('aria-pressed')==='true');
            assert.equal(voteStation,'other_station');
            if (native) {
                assert.equal(await inline.locator('.azns-native-title').textContent(),'Second station track');
                assert.equal(await inline.locator('.azns-native-like button').getAttribute('aria-pressed'),'true');
                assert.equal(await inline.getByRole('slider',{name:'Volume'}).inputValue(),'0.37');
            }
            assert.equal(await audio.evaluate(el=>el.volume),.37);
            if (native && width===1280) {
                assert.equal(await page.evaluate(()=>navigator.mediaSession?.metadata?.title),'Second station track');
                assert.equal(await page.evaluate(()=>navigator.mediaSession?.playbackState),'playing');
                const reconnectLoads=streamLoads;
                await audio.evaluate(el=>el.dispatchEvent(new Event('ended')));
                await page.waitForFunction(()=>document.querySelector('.azns-sticky-panel').classList.contains('azns-sticky-playing'));
                assert.ok(streamLoads>reconnectLoads,'Interrupted live stream must reconnect');
            }
            if (process.env.AZNS_STICKY_SCREENSHOT && width===1280) await page.screenshot({path:process.env.AZNS_STICKY_SCREENSHOT});
            await panel.getByRole('button',{name:'Pause radio',exact:true}).click();
            assert.equal(await art.evaluate(el=>getComputedStyle(el).animationPlayState),'paused');
            assert.equal(await audio.evaluate(el=>el.paused),true);
            if (!native) assert.equal(await original.getAttribute('src'),originalSrc);
            await panel.getByRole('button',{name:'Close mini player'}).click();
            await page.locator('body > .azns-sticky-docked').waitFor({state:'detached'});
            await page.locator('#scroller').evaluate(el=>{el.scrollTop=0});
            await page.waitForTimeout(100);
            await page.locator('#scroller').evaluate(el=>{el.scrollTop=500});
            await page.locator('body > .azns-sticky-docked').waitFor();
            assert.equal(await panel.getByRole('button',{name:'Play radio',exact:true}).count(),1);
            await panel.getByRole('button',{name:'Play radio',exact:true}).click();
            await page.waitForFunction(()=>document.querySelector('.azns-sticky-panel').classList.contains('azns-sticky-playing'));
            const returnLoads=streamLoads, returnSrc=await audio.getAttribute('src');
            await page.locator('#scroller').evaluate(el=>{el.scrollTop=0});
            await panel.waitFor({state:'hidden'});
            if (native) {
                assert.equal(await audio.evaluate(el=>el.paused), false);
                assert.equal(await audio.getAttribute('src'),returnSrc);
                assert.equal(streamLoads,returnLoads,'Native undock must not reconnect audio');
                await inline.getByRole('button',{name:'Pause radio',exact:true}).click();
                assert.equal(await audio.evaluate(el=>el.paused),true);
            } else {
                assert.equal(await original.getAttribute('src'),originalSrc);
                assert.equal(await audio.evaluate(el=>el.paused),true);
                await page.frameLocator('.azns-player-embed iframe').getByText('Original public player').waitFor();
            }
            if (native && width===1280) {
                // Reinitialize in the same document, as after history restoration,
                // and verify a saved selection/zero-autoplay.
                await page.evaluate(()=>{window.dispatchEvent(new PageTransitionEvent('pagehide'));window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));});
                await page.waitForFunction(()=>document.querySelector('.azns-native-title').textContent==='Second station track');
                assert.equal(await inline.getByRole('slider',{name:'Volume'}).inputValue(),'0.37');
                assert.equal(await audio.evaluate(el=>el.paused),true,'Remembering station must not autoplay');
            }
            assert.deepEqual(issues,[]);
            await page.close();
        }
        console.log('Chromium sticky player: iframe fallback and native seamless audio across scroll/return, transparent native card, shared multicolor progress, transport/volume palette, synchronized votes, station metadata and mobile dismissal passed.');
    } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
