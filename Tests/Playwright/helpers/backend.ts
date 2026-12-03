import { Page, expect } from '@playwright/test';
import { mockLogin } from './mockLogin';

export const OAUTH2_LOGIN_PROVIDER = '1616569531';
export const PASSWORD_LOGIN_PROVIDER = '1433416747';

export async function startBackendOAuth2Login(page: Page, providerId: string): Promise<void> {
    await page.goto(`/typo3/login?loginProvider=${OAUTH2_LOGIN_PROVIDER}`);
    await page.click(`button[name="oauth2-provider"][value="${providerId}"]`);
}

export async function loginToBackendWithPassword(page: Page, username: string, password: string): Promise<void> {
    await page.goto(`/typo3/login?loginProvider=${PASSWORD_LOGIN_PROVIDER}`);
    await page.fill('#t3-username', username);
    await page.fill('#t3-password', password);
    await page.click('#t3-login-submit');
}

// Links a provider through the core "Manage providers" view of the user settings, as a logged-in user.
export async function linkProviderInUserSettings(page: Page, providerId: string, persona: string): Promise<void> {
    const setupModuleHref = await page.locator('a[href*="/module/user/setup"]').first().getAttribute('href');
    await page.goto(setupModuleHref!);
    const manageProvidersHref = await page.locator('a[href*="/oauth2/manage/providers"]').getAttribute('href');
    await page.goto(manageProvidersHref!);
    await expect(page.locator(`#${providerId}-provider .badge-info`)).toBeVisible();

    const popupPromise = page.waitForEvent('popup');
    await page.locator(`#${providerId}-provider button[data-oauth2-provider]`).click();
    const popup = await popupPromise;
    const popupClosed = popup.waitForEvent('close');
    await mockLogin(popup, persona);
    await popupClosed;

    await expect(page.locator(`#${providerId}-provider .badge-success`)).toBeVisible();
}

export async function expectBackendLoggedIn(page: Page, realName: string): Promise<void> {
    await expect(page.locator('.scaffold-header')).toBeVisible();
    await expect(page.locator('.scaffold-toolbar')).toContainText(realName);
}

export async function expectBackendLoginFailed(page: Page): Promise<void> {
    await expect(page).toHaveURL(/\/typo3\/login/);
    await expect(page.locator('.scaffold-header')).toHaveCount(0);
}
