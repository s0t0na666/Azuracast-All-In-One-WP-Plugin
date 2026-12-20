/* Real Chromium test of both rendered station players against theme hover CSS. */
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const normal = 'rgb(18, 167, 204)';
const transparent = 'rgba(0, 0, 0, 0)';
const root = path.join(__dirname, '../..');
const fixture = fs.readFileSync(process.env.AZNS_HOVER_FIXTURE, 'utf8');
const frontCSS = fs.readFileSync(path.join(root, 'assets/css/front.css'), 'utf8');
const adminCSS = fs.readFileSync(path.join(root, 'assets/css/admin.css'), 'utf8');
const stickyFixture = fs.readFileSync(process.env.AZNS_HOVER_FIXTURE + '.sticky', 'utf8');
const stickyJS = fs.readFileSync(path.join(root,'assets/js/sticky.js'),'utf8');
const adminJS = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
const color = locator => locator.evaluate(el => getComputedStyle(el).color);
// Reproduce the reported pink hover background, including aggressive theme !important rules.
const themeCSS = '#theme-root button.azns-like-button:hover,#theme-root button.azns-like-button:active,#theme-root button.azns-like-button:focus,#theme-root button.azns-like-button[aria-pressed="true"],#theme-root button.azns-like-button:disabled { background:#8f2447 linear-gradient(#8f2447,#8f2447) !important; box-shadow:0 0 0 10px #8f2447 !important; } .theme button:hover::before,.theme button:hover::after{content:"";display:block;background:#8f2447 !important;position:absolute;inset:0} #theme-root button:hover .azns-heart {color:#8f2447 !important;background:#8f2447 !important}';
async function appearance(button, heart) {
    for (const locator of [button,heart]) {
        const styles = await locator.evaluate(el => {
            const s=getComputedStyle(el);return [s.backgroundColor,s.backgroundImage,s.boxShadow];
        });
        assert.deepEqual(styles,[transparent,'none','none'],'Theme must not paint the heart or button background');
    }
    assert.equal(await color(heart),normal);
    for (const pseudo of ['::before','::after']) {
        assert.equal(await button.evaluate((el,p)=>getComputedStyle(el,p).content,pseudo),'none');
    }
}
async function populate(page) {
    await page.route('**/*', route => route.abort());
    await page.setContent('<style>' + frontCSS + '</style><div id="theme-root" class="theme">' + fixture + '</div><style>'+themeCSS+'</style>', {waitUntil:'domcontentloaded'});
    const buttons = page.locator('.azns-like-button');
    assert.equal(await buttons.count(), 2);
    await buttons.evaluateAll(els => els.forEach(el => { el.disabled = false; }));
    return buttons;
}
(async () => {
    const browser = await chromium.launch({headless:true});
    try {
        const page = await browser.newPage({viewport:{width:1000,height:800}});
        const buttons = await populate(page);
        for (let i=0; i<2; i++) {
            const button = buttons.nth(i);
            const heart = button.locator('.azns-heart');
            const before = await button.boundingBox();
            for (const liked of [false,true]) {
                await button.evaluate((el,value) => {
                    el.setAttribute('aria-pressed', String(value));
                    el.querySelector('.azns-heart').textContent = value ? '♥' : '♡';
                }, liked);
                assert.equal(await heart.textContent(),liked?'♥':'♡');
                await page.mouse.move(0,0);
                await appearance(button,heart);
                await button.hover();
                await appearance(button,heart);
                await page.mouse.down();
                await appearance(button,heart);
                await page.mouse.up();
                await page.mouse.move(0,0);
                await appearance(button,heart);
                assert.deepEqual(await button.boundingBox(),before,'Interaction cannot resize or move the button');
            }
            await button.evaluate(el => {el.disabled=true});
            await button.hover();
            await appearance(button,heart);
            await button.evaluate(el => {el.disabled=false});
        }
        await page.mouse.move(0,0);
        await page.keyboard.press('Tab');
        await buttons.first().focus();
        assert.equal(await buttons.first().evaluate(el=>getComputedStyle(el).outlineStyle),'solid');
        await appearance(buttons.first(),buttons.first().locator('.azns-heart'));
        const touch = await browser.newPage({viewport:{width:390,height:844},hasTouch:true,isMobile:true});
        const touchButtons = await populate(touch);
        await touchButtons.first().tap();
        await appearance(touchButtons.first(),touchButtons.first().locator('.azns-heart'));
        await page.setContent('<style>'+adminCSS+'</style><div class="azns-admin"><input id="azns-heart-color" type="color" value="#12a7cc"><span id="azns-heart-preview" style="--azns-preview-color:#12a7cc">♥</span></div>');
        await page.addScriptTag({content:adminJS});
        const preview = page.locator('#azns-heart-preview');
        await page.locator('#azns-heart-color').evaluate(el=>{el.value='#aabbcc';el.dispatchEvent(new Event('input'))});
        await preview.hover();
        assert.equal(await color(preview),'rgb(170, 187, 204)');
        assert.equal(await page.locator('input[type=color]').count(),1);
        for (const width of [1000,390]) {
            const sticky = await browser.newPage({viewport:{width,height:700}});
            let loads=0;
            await sticky.route('**/*', route => { loads++; return route.fulfill({contentType:'text/html',body:'<p>Radio player fixture</p>'}); });
            await sticky.setContent('<style>'+frontCSS+'</style><div style="height:80px"></div>'+stickyFixture+'<div style="height:2000px"></div>');
            await sticky.addScriptTag({content:stickyJS});
            const original = sticky.locator('.azns-sticky-panel iframe');
            await original.evaluate(el=>{el.loading='eager';el.dataset.original='true'});
            await sticky.waitForFunction(()=>document.querySelector('.azns-sticky-panel iframe')?.dataset.original==='true');
            await sticky.frameLocator('.azns-sticky-panel iframe').getByText('Radio player fixture').waitFor();
            const originalLoads=loads;
            await sticky.evaluate(()=>window.scrollTo(0,500));
            await sticky.locator('.azns-sticky-docked').waitFor();
            assert.equal(await original.count(),1);
            assert.equal(await original.getAttribute('data-original'),'true');
            const box=await sticky.locator('.azns-sticky-panel').boundingBox();
            assert.ok(box.x>=-1 && box.x+box.width<=width+1 && box.y>=0 && box.y+box.height<=701,'Docked player outside viewport');
            await sticky.getByRole('button',{name:'Return player to page'}).click();
            await sticky.locator('.azns-sticky-docked').waitFor({state:'detached'});
            assert.equal(loads,originalLoads,'Docking must not reload the iframe');
            await sticky.close();
        }
        console.log('Chromium desktop/mobile sticky player retains one iframe without reloading.');
        console.log('Chromium: #8f2447 theme hover/active/focus/disabled/pressed backgrounds blocked, both station hearts retain one color, focus ring, touch and live preview passed.');
    } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1});
