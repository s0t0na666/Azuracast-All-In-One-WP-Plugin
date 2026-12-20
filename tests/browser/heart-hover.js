/* Real Chromium test, using the actual shortcodes rendered by the PHP regression script.
 * Run only with a disposable test fixture; no external page is requested. */
const { chromium } = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const normal = 'rgb(18, 167, 204)';
const hover = 'rgb(250, 117, 68)';
const root = path.join(__dirname, '../..');
const fixture = fs.readFileSync(process.env.AZNS_HOVER_FIXTURE, 'utf8');
const frontCSS = fs.readFileSync(path.join(root, 'assets/css/front.css'), 'utf8');
const adminCSS = fs.readFileSync(path.join(root, 'assets/css/admin.css'), 'utf8');
const adminJS = fs.readFileSync(path.join(root, 'assets/js/admin.js'), 'utf8');
const color = locator => locator.evaluate(el => getComputedStyle(el).color);
async function populate(page) {
    await page.route('**/*', route => route.abort()); // do not contact station URLs
    await page.setContent('<style>' + frontCSS + '</style>' + fixture, {waitUntil:'domcontentloaded'});
    const buttons = page.locator('.azns-like-button');
    assert.equal(await buttons.count(), 2);
    await buttons.evaluateAll(els => els.forEach(el => { el.disabled = false; }));
    return buttons;
}
(async () => {
    const browser = await chromium.launch({headless:true});
    try {
        const page = await browser.newPage({viewport:{width:1000,height:800}});
        assert.ok(await page.evaluate(() => matchMedia('(hover:hover) and (pointer:fine)').matches));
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
                await page.mouse.move(0,0);
                assert.equal(await color(heart), normal);
                await button.hover();
                assert.equal(await color(heart), hover);
                await page.mouse.move(0,0);
                assert.equal(await color(heart), normal);
                assert.deepEqual(await button.boundingBox(),before, 'Hover cannot shift or resize button');
            }
            await button.evaluate(el => {el.disabled=true});
            await button.hover();
            assert.equal(await color(heart),normal,'Disabled heart cannot display interactive hover');
            await button.evaluate(el => {el.disabled=false});
        }
        await page.mouse.move(0,0);
        await page.keyboard.press('Tab');
        await buttons.first().focus();
        // On keyboard navigation a visible focus ring remains independent of hover colors.
        assert.equal(await buttons.first().evaluate(el=>getComputedStyle(el).outlineStyle),'solid');
        const touch = await browser.newPage({viewport:{width:390,height:844},hasTouch:true,isMobile:true});
        const touchButtons = await populate(touch);
        assert.equal(await touch.evaluate(()=>matchMedia('(hover:hover) and (pointer:fine)').matches),false);
        await touchButtons.first().tap();
        assert.equal(await color(touchButtons.first().locator('.azns-heart')),normal,'Tap must not leave a persistent hover color');

        await page.setContent('<style>'+adminCSS+'</style><div class="azns-admin"><input id="azns-heart-color" type="color" value="#12a7cc"><input id="azns-heart-hover-color" type="color" value="#fa7544"><span id="azns-heart-preview" style="--azns-preview-color:#12a7cc;--azns-preview-hover:#fa7544">♥</span></div>');
        await page.addScriptTag({content:adminJS});
        const preview = page.locator('#azns-heart-preview');
        await page.locator('#azns-heart-hover-color').evaluate(el=>{el.value='#33ee55';el.dispatchEvent(new Event('input'))});
        await preview.hover();
        assert.equal(await color(preview),'rgb(51, 238, 85)');
        await page.mouse.move(0,0);
        assert.equal(await color(preview),normal);
        await page.locator('#azns-heart-color').evaluate(el=>{el.value='#aabbcc';el.dispatchEvent(new Event('input'))});
        assert.equal(await color(preview),'rgb(170, 187, 204)');
        console.log('Chromium: two station colors, filled/outline states, hover exit, disabled state, keyboard focus, touch behavior and live admin preview passed.');
    } finally { await browser.close(); }
})().catch(error => {console.error(error);process.exitCode=1});
