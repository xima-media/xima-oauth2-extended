import { test, expect, Page } from '@playwright/test';
import { mockLogin } from './helpers/mockLogin';
import { query, queryOne, quote } from './helpers/database';

function countFrontendIdentities(identifier: string, provider = 'mock-fe'): number {
    return Number(queryOne(`SELECT COUNT(*) FROM tx_oauth2_feuser_provider_configuration WHERE provider = ${quote(provider)} AND identifier = ${quote(identifier)}`));
}

async function loginAndReadUserId(page: Page, persona: string, provider = 'mock-fe'): Promise<string> {
    await page.context().clearCookies();
    await page.goto(`/?logintype=login&oauth2-provider=${provider}`);
    await mockLogin(page, persona);
    await page.goto('/');
    return (await page.locator('#fe-user-id').textContent()) ?? '';
}

// The site's storage folder is pid 2; pid 3 belongs to another site.
test.describe('Frontend linking within the storage folder', () => {
    test('A4: a user of another storage folder is neither logged in nor linked', async ({ page }) => {
        query("DELETE FROM tx_oauth2_feuser_provider_configuration WHERE identifier = 'fe-otherpid'");

        expect(await loginAndReadUserId(page, 'fe-otherpid')).toMatch(/^0?$/);
        expect(countFrontendIdentities('fe-otherpid')).toBe(0);
    });

    test('A4: a user of the storage folder is linked once', async ({ page }) => {
        query("DELETE FROM tx_oauth2_feuser_provider_configuration WHERE identifier = 'fe-member'");

        expect(await loginAndReadUserId(page, 'fe-member')).toBe('22');
        expect(await loginAndReadUserId(page, 'fe-member')).toBe('22');
        expect(countFrontendIdentities('fe-member')).toBe(1);
    });

    test('a missing email_verified claim links only through a trusted provider', async ({ page }) => {
        query("DELETE FROM tx_oauth2_feuser_provider_configuration WHERE identifier = 'fe-noclaim'");

        expect(await loginAndReadUserId(page, 'fe-noclaim')).toMatch(/^0?$/);
        expect(countFrontendIdentities('fe-noclaim')).toBe(0);

        expect(await loginAndReadUserId(page, 'fe-noclaim', 'mock-fe-trusted')).toBe('23');
        expect(await loginAndReadUserId(page, 'fe-noclaim', 'mock-fe-trusted')).toBe('23');
        expect(countFrontendIdentities('fe-noclaim', 'mock-fe-trusted')).toBe(1);
    });

    test('a user links the provider in the manage providers plugin after a password login', async ({ page }) => {
        query("DELETE FROM tx_oauth2_feuser_provider_configuration WHERE identifier = 'fe-self'");

        // The login matcher refuses this account
        expect(await loginAndReadUserId(page, 'fe-self')).toMatch(/^0?$/);
        expect(countFrontendIdentities('fe-self')).toBe(0);

        await page.context().clearCookies();
        await page.goto('/login');
        await page.fill('input[name="user"]', 'fe-self');
        await page.fill('input[name="pass"]', 'Passw0rd!');
        await page.locator('input[type="submit"]').click();
        await expect(page.locator('#fe-user-id')).toHaveText('24');

        await page.goto('/account');
        await page.locator('#mock-fe-provider a.btn-success').click();
        await mockLogin(page, 'fe-self');
        await expect(page).toHaveURL(/\/account/);
        await expect(page.locator('#mock-fe-provider a.btn-danger')).toBeVisible();
        expect(query("SELECT parentid FROM tx_oauth2_feuser_provider_configuration WHERE provider = 'mock-fe' AND identifier = 'fe-self'")).toEqual(['24']);

        expect(await loginAndReadUserId(page, 'fe-self')).toBe('24');
        expect(countFrontendIdentities('fe-self')).toBe(1);
    });
});
