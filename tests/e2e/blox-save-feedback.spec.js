const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { openPageEditor, performPagePreviewUpdate, frame } = require('./helpers');
const { requestForm } = require('./request-form');
const fixtures = JSON.parse(fs.readFileSync(path.join(__dirname, '../smoke/fixtures.json'), 'utf8'));

test('failed saves persist, repeated saves coalesce, and in-flight edits remain dirty @ci', async ({ page }, testInfo) => {
    await openPageEditor(page, fixtures.blox_page);
    const initial = await page.evaluate(() => window.Alpine.$data(document.body).baseRevision);
    let mode = 'fail', requests = 0, release;
    await page.route('**/admin/blox_page_api.php*', async route => {
        const action = requestForm(route.request()).get('action');
        if (action !== 'save_draft') return route.continue();
        requests++;
        if (mode === 'wait') await new Promise(resolve => { release = resolve; });
        await route.fulfill({ json: mode === 'fail' ? { code: 1, msg: 'Test failure' } : { code: 0, data: { base_revision: 'test-revision' } } });
    });
    await performPagePreviewUpdate(page, () => page.evaluate(() => {
        const app = window.Alpine.$data(document.body);
        app.sections[0].settings.bg_color = '#eeeeee';
        app.refreshPreview();
    }));
    await page.evaluate(() => window.Alpine.$data(document.body).save());
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).saveOutcome)).toBe('failed');
    await page.evaluate(() => { window.Alpine.$data(document.body).toastMsg = ''; });
    const mobile = await page.getByTestId('blox-mobile-actions-open').isVisible();
    if (mobile) await page.getByTestId('blox-mobile-actions-open').click();
    const status = page.getByTestId(mobile ? 'blox-mobile-save-status' : 'blox-dirty');
    const failedText = await page.evaluate(() => window.Alpine.$data(document.body).uiText.saveStatusFailed);
    await expect(status).toHaveText(failedText);
    expect(await page.evaluate(() => window.Alpine.$data(document.body).baseRevision)).toBe(initial);
    await page.screenshot({ path: testInfo.outputPath('save-failed.png') });
    mode = 'wait';
    await page.evaluate(() => { const app = window.Alpine.$data(document.body); app.save(); app.save(); });
    await expect.poll(() => requests).toBe(2);
    await expect.poll(() => typeof release).toBe('function');
    await page.evaluate(() => { window.Alpine.$data(document.body).sections[0].settings.bg_color = '#dddddd'; });
    release();
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).saving)).toBe(false);
    expect(await page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(true);
    await expect(status).toHaveText(await page.evaluate(() => window.Alpine.$data(document.body).uiText.unsaved));
    mode = 'success';
    await page.evaluate(() => window.Alpine.$data(document.body).save());
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(false);
    await expect(status).toContainText(await page.evaluate(() => window.Alpine.$data(document.body).uiText.draftSaved));
});

test('a failed canvas keeps the document and can retry without saving @ci', async ({ page }) => {
    await openPageEditor(page, fixtures.blox_page);
    const before = await page.evaluate(() => window.Alpine.$data(document.body).documentData());
    // 比较画布文档本身（srcdoc + 区块），不比较 innerText：插入轨道「添加区块」在画布加载后才异步挂上，
    // 机器快时 innerText 会在这之前取样（2.3.4 本地复测 3 次失败 2 次）。
    const canvasState = () => page.getByTestId('blox-canvas').evaluate(f => ({
        srcdoc: f.srcdoc,
        sections: Array.from(f.contentDocument.querySelectorAll('[data-yk-sec]')).map(s => {
            const copy = s.cloneNode(true);
            copy.querySelectorAll('.yk-insert-rail').forEach(rail => rail.remove());
            return s.getAttribute('data-yk-sec') + ':' + copy.textContent.replace(/\s+/g, ' ').trim();
        }),
    }));
    await expect.poll(async () => (await canvasState()).sections.length).toBeGreaterThan(0);
    const canvasBefore = await canvasState();
    let failed = true, writes = 0;
    await page.route('**/admin/blox_page_api.php*', async route => {
        const action = requestForm(route.request()).get('action');
        if (action !== 'preview') writes++;
        if (failed && action === 'preview') return route.fulfill({ status: 503, body: 'Unavailable' });
        return route.continue();
    });
    await page.evaluate(() => window.Alpine.$data(document.body).refreshPreview());
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).previewFailed)).toBe(true);
    expect(await canvasState()).toEqual(canvasBefore);
    const mobile = await page.getByTestId('blox-mobile-actions-open').isVisible();
    if (mobile) await page.getByTestId('blox-mobile-actions-open').click();
    failed = false;
    const retry = page.getByTestId(mobile ? 'blox-mobile-preview-retry' : 'blox-preview-retry');
    await expect(retry).toBeVisible();
    if (mobile) expect((await retry.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await retry.click();
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).previewFailed)).toBe(false);
    expect(await page.evaluate(() => window.Alpine.$data(document.body).documentData())).toBe(before);
    expect(writes).toBe(0);
});

test('malformed or HTTP-error save responses cannot acknowledge an unblurred image edit @ci', async ({ page }) => {
    await openPageEditor(page, fixtures.blox_page);
    await performPagePreviewUpdate(page, () => page.evaluate(() => {
        const app = window.Alpine.$data(document.body);
        app.selectSection(app.sections.length - 1, false);
        app.addElement(app.elementLib.find(el => el.type === 'image'));
        app.mobilePanel = 'settings';
        app.refreshPreview();
    }));
    let payload;
    let response = { json: {} };
    await page.route('**/admin/blox_page_api.php*', async route => {
        const params = requestForm(route.request());
        if (params.get('action') !== 'save_draft') return route.continue();
        payload = params.get('blocks_data');
        await route.fulfill(response);
    });
    await page.getByTestId('blox-element-image-url').fill('/images/company-about-v2.webp');
    await expect(page.getByTestId('blox-element-image-url')).toBeFocused();
    await page.evaluate(() => window.Alpine.$data(document.body).save());
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).saveOutcome)).toBe('failed');
    expect(payload).toContain('/images/company-about-v2.webp');
    expect(await page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(true);
    response = { status: 503, json: { code: 0 } };
    await page.evaluate(() => window.Alpine.$data(document.body).save());
    await expect.poll(() => page.evaluate(() => window.Alpine.$data(document.body).saveOutcome)).toBe('failed');
    expect(await page.evaluate(() => window.Alpine.$data(document.body).dirty)).toBe(true);
});

// 2.3.4：预览失败的原因常驻在画布区域并可重试（以前只有 6 秒的 toast）。
// 首次预览就失败 → 盖住空白画布的错误面板；已有成功预览 → 保留它，只显示顶部横条。
test('preview failures stay visible in the canvas, keep the last good preview, and retry @ci', async ({ page }, testInfo) => {
    let mode = 'rejected', writes = 0;
    await page.route('**/admin/blox_page_api.php*', async route => {
        const action = requestForm(route.request()).get('action');
        if (action !== 'preview') { writes++; return route.continue(); }
        expect(route.request().headers()['x-requested-with']).toBe('XMLHttpRequest');
        if (mode === 'rejected') return route.fulfill({ json: { code: 1, msg: 'Existing professional settings are protected.', data: null } });
        if (mode === 'empty') return route.fulfill({ status: 200, contentType: 'text/html', body: '' });
        if (mode === 'session') return route.fulfill({ status: 401, json: { code: 401, msg: 'Please sign in first', data: null } });
        if (mode === 'forbidden') return route.fulfill({ status: 403, json: { code: 403, msg: 'Permission denied by test', data: null } });
        return route.continue();
    });
    await openPageEditor(page, fixtures.blox_page);
    const app = (expr) => page.evaluate(expr);
    const panel = page.getByTestId('blox-canvas-preview-error');
    const banner = page.getByTestId('blox-canvas-preview-stale');

    // 首次预览被拒：错误面板 + 服务端原因 + 重试；画布里没有原始 JSON
    await expect(panel).toBeVisible();
    await expect(panel).toHaveAttribute('role', 'alert');
    await expect(page.getByTestId('blox-canvas-preview-error-message')).toHaveText('Existing professional settings are protected.');
    await expect(banner).toBeHidden();
    expect(await (await frame(page)).locator('body').innerText().catch(() => '')).not.toContain('"code"');
    await page.screenshot({ path: testInfo.outputPath('preview-error-panel.png') });

    // 重试成功：面板消失，画布渲染
    mode = 'ok';
    await page.getByTestId('blox-canvas-preview-error-retry').click();
    await expect(panel).toBeHidden();
    await expect.poll(() => app(() => window.Alpine.$data(document.body).previewFailed)).toBe(false);
    await expect.poll(async () => (await frame(page)).locator('[data-yk-sec]').count()).toBeGreaterThan(0);
    const canvasGood = await (await frame(page)).locator('body').innerText();

    // 空的 HTTP 200：保留上次的预览，只显示横条
    mode = 'empty';
    await app(() => window.Alpine.$data(document.body).refreshPreview());
    await expect(banner).toBeVisible();
    await expect(panel).toBeHidden();
    const text = await app(() => window.Alpine.$data(document.body).uiText);
    await expect(page.getByTestId('blox-canvas-preview-stale-message')).toHaveText(text.previewEmptyResponse);
    expect(await (await frame(page)).locator('body').innerText()).toBe(canvasGood);
    await page.screenshot({ path: testInfo.outputPath('preview-error-banner.png') });

    // 非 2xx JSON 保住服务端原因；会话过期（401 JSON）显示会话提示
    mode = 'forbidden';
    await app(() => window.Alpine.$data(document.body).refreshPreview());
    await expect(page.getByTestId('blox-canvas-preview-stale-message')).toHaveText('Permission denied by test');
    mode = 'session';
    await app(() => window.Alpine.$data(document.body).refreshPreview());
    await expect(page.getByTestId('blox-canvas-preview-stale-message')).toHaveText(text.previewSessionExpired);
    // 在别的标签页重新登录后，本页的旧 CSRF 令牌换来 403：仍提示「重新登录后刷新编辑器」，不显示「非法请求」
    mode = 'forbidden';
    await app(() => window.Alpine.$data(document.body).refreshPreview());
    await expect.poll(() => app(() => window.Alpine.$data(document.body).previewLoading)).toBe(false);
    await expect(page.getByTestId('blox-canvas-preview-stale-message')).toHaveText(text.previewSessionExpired);
    expect(await (await frame(page)).locator('body').innerText()).toBe(canvasGood);

    // 横条里的重试
    mode = 'ok';
    await page.getByTestId('blox-canvas-preview-stale-retry').click();
    await expect(banner).toBeHidden();
    await expect.poll(() => app(() => window.Alpine.$data(document.body).previewError)).toBe(null);
    expect(writes).toBe(0);
});
