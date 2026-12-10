const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({channel: 'chrome', args:['--no-sandbox']});
    try {
        for (const width of [320, 390, 430]) {
            const page = await browser.newPage({viewport:{width,height:844},isMobile:true});
            await page.goto('http://127.0.0.1:8123/tests/settings-layout.php');
            await page.locator('#tm-choice').selectOption('0');
            const fields = page.locator('.tm-preferences, .tm-actions > *, footer');
            await fields.last().waitFor();
            const boxes = await fields.evaluateAll(nodes => nodes.map(n => n.getBoundingClientRect().toJSON()));
            assert.equal(boxes.length,4);
            for (let i=1;i<boxes.length;i++) assert.ok(boxes[i].top >= boxes[i-1].bottom-1);
            for (const b of boxes.slice(1,3)) {
                assert.ok(b.height>=44 && b.left>=0 && b.right<=width+1);
                assert.ok(Math.abs(b.width-boxes[0].width)<2);
            }
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1;});
