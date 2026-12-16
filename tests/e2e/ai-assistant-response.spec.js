const { test, expect } = require('@playwright/test');

test('AI assistant shows gateway and login errors and keeps JSON replies @ci', async ({ page }, info) => {
  test.skip(info.project.name !== 'desktop-1440', 'one viewport is enough');

  await page.goto('/admin/setting_ai.php');
  await page.locator('#aiApiKey').fill('test-key-for-intercepted-requests');
  await page.getByTestId('ai-profile-save').click();
  await page.waitForURL(/\?profile=\d+/);

  let reply;
  let requests = 0;
  await page.route('**/admin/api_ai_agent.php', async route => {
    requests++;
    const request = route.request();
    expect(request.method()).toBe('POST');
    expect(request.headers()['x-requested-with']).toBe('XMLHttpRequest');
    expect(request.postData()).toContain('name="_token"');
    await route.fulfill(reply);
  });

  await page.goto('/admin/ai_assistant.php');
  const fullPage = page.locator('#promptInput');
  reply = { status: 504, contentType: 'text/html', body: '<html><h1>Gateway timeout</h1></html>' };
  await fullPage.fill('给文章 #79 生成 SEO 摘要');
  await fullPage.press('Enter');
  await expect(page.getByText('AI 助手请求超时，请稍后重试 (HTTP 504)', { exact: true })).toBeVisible();
  await expect(page.getByText('Gateway timeout', { exact: false })).toHaveCount(0);

  await page.goto('/admin/setting_ai.php');
  await page.locator('[data-yk-tb-item="ai"] button[data-yk-tb-trigger]').click();
  const bubble = page.locator('#aiAssistantPrompt');
  await page.getByRole('button', { name: '生成 SEO 摘要', exact: true }).click();
  await expect(bubble).toBeFocused();
  await expect(bubble).toHaveValue('生成 SEO 摘要，文章标题或 ID： ');
  expect(requests).toBe(1);
  reply = { status: 401, contentType: 'text/html', body: '<html><h1>Sign in</h1></html>' };
  await bubble.fill('给文章 #1 生成 SEO 摘要');
  await bubble.press('Enter');
  await expect(page.getByText('登录已过期，请刷新页面重新登录', { exact: true })).toBeVisible();

  reply = { status: 403, json: { code: 403, msg: '非法请求' } };
  await bubble.fill('重新生成');
  await bubble.press('Enter');
  await expect(page.getByText('非法请求', { exact: true })).toBeVisible();

  reply = { json: { success: true, content: 'SEO 摘要已暂存', proposals: [{ id: 'p1', summary: '文章 #79 的 SEO 摘要' }], proposal_set_id: 'set-1' } };
  await bubble.fill('再试一次');
  await bubble.press('Enter');
  await expect(page.getByText('SEO 摘要已暂存', { exact: true })).toBeVisible();
  await expect(page.getByText('文章 #79 的 SEO 摘要', { exact: true })).toBeVisible();
  await expect(bubble).toBeEnabled();
});
