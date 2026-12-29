// Test the real upload widget offline. PHP integration tests cover the ZIP response.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright-core');

async function run(phpbb, gallery) {
    const template = path.join(gallery, 'core/styles/all/template');
    const footer = fs.readFileSync(path.join(template, 'event/overall_footer_after.html'), 'utf8');
    const directory = path.join(phpbb, 'phpBB/assets/javascript');
    const jquery = fs.readdirSync(directory).find(name => /^jquery-[\d.]+\.min\.js$/.test(name));
    const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || '/usr/bin/google-chrome'});
    try {
        const page = await browser.newPage({offline: true, serviceWorkers: 'block'});
        // Use the real multipart XHR path with an intercepted origin. No network access.
        const origin = 'https://gallery.test';
        await page.route(origin + '/', route => route.fulfill({contentType: 'text/html', body:
            '<form id="postform"><div id="covverall"><div class="files"></div></div></form>' +
            '<div id="outputTarget"><div class="inner"><div class="containuploads"></div></div></div>'}));
        await page.goto(origin + '/');
        await page.addScriptTag({path: path.join(directory, jquery)});
        for (const [, file] of footer.matchAll(/INCLUDEJS @phpbbgallery_core\/(js\/[^ ]+)/g)) {
            await page.addScriptTag({path: path.join(template, file)});
        }
        const script = footer.split('<script>')[1].split('</script>')[0]
            .replace('{S_ALBUM_ACTION}', '/upload').replace('{LA_NO_IMAGES_FOUND}', 'No images found.');
        await page.addScriptTag({content: script});
        await page.waitForFunction(() => $('#covverall').fileupload('instance'));
        await page.evaluate(() => {
            const widget = $('#covverall').fileupload('instance');
            const target = $('.containuploads');
            const first = $('<div>').appendTo(target);
            const second = $('<div>').appendTo(target);
            const photo = name => ({name, url: '#' + name, size: 20, thumbnail: 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs='});
            // Two archives finish in reverse order. Each has only one initial upload row.
            widget._trigger('done', null, {context: second, result: {files: [photo('C'), photo('D')]}});
            widget._trigger('done', null, {context: first, result: {files: [{error: 'empty.jpg'}, photo('A'), photo('B')]}});
        });
        const rows = page.locator('.containuploads > .uploadImage');
        // The widget replaces each placeholder in a separate transition.
        await rows.nth(4).waitFor({timeout: 3000});
        assert.equal(await rows.count(), 5);
        assert.equal(await rows.first().locator('.error').textContent(), 'empty.jpg');
        assert.equal(await rows.locator('.preview img').count(), 4);
        assert.deepEqual(await rows.locator('.name a').evaluateAll(links => links.map(a => a.hash)), ['#A', '#B', '#C', '#D']);
        console.log('Quick upload rendered four linked photos and one error in response order, even when requests finished out of order.');
        // A phpBB notice, an empty payload and an HTTP failure use different widget paths.
        const responses = [
            {json: {MESSAGE_TEXT: 'Album quota reached.<br />Please contact the administrator.', S_USER_NOTICE: true}},
            {json: {MESSAGE_TEXT: 'No more than <strong>1</strong> image.', S_USER_NOTICE: true}},
            {json: {MESSAGE_TEXT: 'Quota &amp; limits.<br><a href="/help">Help &lt;here&gt;</a>'}},
            {json: {files: []}},
            {status: 503, body: 'Unavailable'},
            {json: {files: [{error: 'Photo &lt;b&gt;A&lt;/b&gt;.jpg<br />&raquo; <strong>Invalid</strong>'}]}}
        ];
        const uploads = [];
        const pending = [];
        await page.route(origin + '/upload', async route => {
            const req = route.request();
            uploads.push([req.method(), req.headers()['content-type'], req.postDataBuffer().toString()]);
            pending.push(await rows.last().locator('.name').evaluate(node => [node.textContent, node.childElementCount]));
            await route.fulfill(responses[uploads.length - 1] || {status: 500});
        });
        const errors = [];
        for (let i = 0; i < responses.length; i++) {
            await page.evaluate(name => {
                const file = new File(['contents'], name, {type: 'application/zip'});
                $('#covverall').fileupload('add', {files: [file]});
            }, i === 5 ? 'entry<b>5.zip' : 'entry' + i + '.zip');
            const error = rows.nth(5 + i).locator('.error');
            await error.waitFor({timeout: 5000});
            errors.push(await error.textContent());
            assert.equal(await error.locator('*').count(), 0);
        }
        assert.equal(uploads.length, responses.length);
        uploads.forEach(([method, type, body], i) => {
            assert.equal(method, 'POST');
            assert.match(type, /^multipart\/form-data;/);
            const name = i === 5 ? 'entry<b>5.zip' : 'entry' + i + '.zip';
            assert.ok(body.includes('filename="' + name + '"'));
            assert.deepEqual(pending[i], [name, 0]);
        });
        assert.deepEqual(errors.slice(0, 4), [
            'Album quota reached. Please contact the administrator.',
            'No more than 1 image.',
            'Quota & limits. Help <here>',
            'No images found.'
        ]);
        assert.equal(errors[4], 'Service Unavailable');
        assert.equal(errors[5], 'Photo <b>A</b>.jpg » Invalid');
        assert.equal(await rows.locator('.name a').count(), 4);
        console.log('Album and member quota notices displayed. Plain-text notices, empty result and failed XHR verified.');
    } finally {
        await browser.close();
    }
}

run(process.argv[2], process.argv[3] || process.cwd()).catch(error => {
    console.error(error);
    process.exitCode = 1;
});
