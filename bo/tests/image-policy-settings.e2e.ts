import { expect, test } from '@playwright/test';

const initial = {
  maxWidth: 6000, maxHeight: 6000, maxBytes: 10 * 1024 * 1024, coverMaxWidth: 1920,
  presets: {
    thumbnail: { width: 160, height: 160, active: true },
    list: { width: 480, height: 360, active: true },
    cover: { width: 1600, height: 900, active: true },
    modal: { width: 1920, height: 1080, active: true }
  }
};
for (const mode of ['save', 'conflict', 'denied'] as const) {
  test('Documents Settings panel: ' + mode, async ({ page }) => {
    await page.route('**/apibo/auth/browser/refresh?*', route => route.fulfill({ json: { access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00Z', token_type: 'Bearer' } }));
    await page.route('**/apibo/auth/me?*', route => route.fulfill({ json: { id: 1, context: 'bo' } }));
    await page.route('**/apiopen/project', route => route.fulfill({ json: { data: { name: 'QA' } } }));
    await page.route('**/apibo/settings?*', route => route.fulfill({ json: { data: [] } }));
    let reads = 0;
    let writes = 0;
    let policy = structuredClone(initial);
    let revision = 'a'.repeat(64);
    await page.route('**/apibo/documents/image-policy?*', async route => {
      if (route.request().method() === 'GET') {
        reads++;
        if (mode === 'denied') return route.fulfill({ status: 403, json: { error: { code: 'forbidden' } } });
        return route.fulfill({ json: { data: { policy, revision } } });
      }
      writes++;
      expect(route.request().method()).toBe('PUT');
      const body = route.request().postDataJSON();
      expect(body).toEqual({ revision, policy: { ...initial, maxBytes: 12 * 1024 * 1024, coverMaxWidth: 2560, presets: { ...initial.presets, list: { ...initial.presets.list, active: false } } } });
      if (mode === 'conflict') {
        revision = 'b'.repeat(64);
        return route.fulfill({ status: 409, json: { error: { code: 'image_policy_conflict' } } });
      }
      policy = body.policy;
      revision = 'b'.repeat(64);
      return route.fulfill({ json: { data: { policy, revision } } });
    });
    await page.goto('http://localhost:4173/settings');
    const panel = page.locator('[data-settings-panel="documents"]');
    await expect.poll(() => reads).toBeGreaterThan(0);
    if (mode === 'denied') {
      await expect(page.getByText(/Aucun paramètre|No settings/).first()).toBeVisible();
      await expect(panel).toHaveCount(0);
      expect(writes).toBe(0);
      return;
    }
    await expect(panel).toHaveCount(1);
    await expect(page.locator('.bo-nav a[href$="/documents"]')).toHaveCount(0);
    await panel.locator('summary').click();
    const weight = panel.locator('#image-max-mib');
    await expect(weight).toHaveValue('10');
    await expect(weight).toHaveClass(/\bbo-control\b/);
    await expect(weight).toHaveCSS('min-height', '44px');
    await expect(weight).toHaveCSS('border-radius', '4px');
    await expect(panel.locator('.image-policy fieldset.bo-panel.bo-fieldset').first()).toHaveCSS('border-radius', '6px');
    await expect(panel.locator('[data-image-preset="list"] input[type=checkbox]')).not.toHaveClass(/\bbo-control\b/);
    await expect(panel.locator('.image-policy .dimensions').first()).toHaveCSS('display', 'grid');
    const coverWidth = panel.locator('#image-cover-max-width');
    await expect(coverWidth).toHaveValue('1920');
    const save = panel.getByRole('button', { name: /Enregistrer les paramètres d’images|Save image settings/ });
    await expect(save).toBeDisabled();
    await weight.fill('0');
    await expect(save).toBeDisabled();
    await weight.fill('12');
    await coverWidth.fill('0');
    await expect(save).toBeDisabled();
    await coverWidth.fill('2560');
    await panel.locator('[data-image-preset="list"] input[type=checkbox]').uncheck();
    await expect(save).toBeEnabled();
    expect(writes).toBe(0);
    await save.click();
    await expect.poll(() => writes).toBe(1);
    await expect(save).toBeDisabled();
    if (mode === 'conflict') {
      await expect(panel.getByRole('alert')).toContainText(/ont changé|changed since/);
      await expect(weight).toBeDisabled();
      await panel.getByRole('button', { name: /Recharger les paramètres enregistrés|Reload saved settings/ }).click();
      await expect(weight).toHaveValue('10');
      await expect(coverWidth).toHaveValue('1920');
      await expect(weight).toBeEnabled();
    } else {
      await expect(panel.getByText(/Paramètres d’images enregistrés|Image settings saved/)).toBeVisible();
      await expect(weight).toHaveValue('12');
      await expect(coverWidth).toHaveValue('2560');
    }
    expect(writes).toBe(1);
  });
}
