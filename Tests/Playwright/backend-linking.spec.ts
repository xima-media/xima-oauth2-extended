import { test, expect } from '@playwright/test';
import {
    startBackendOAuth2Login,
    expectBackendLoggedIn,
    expectBackendLoginFailed,
    loginToBackendWithPassword,
    linkProviderInUserSettings,
} from './helpers/backend';
import { mockLogin } from './helpers/mockLogin';
import { query, queryOne, quote, countBackendIdentities } from './helpers/database';

test.describe('Backend linking of existing accounts', () => {
    test.describe.configure({ mode: 'serial' });

    test.beforeEach(() => {
        query('DELETE FROM be_sessions');
    });

    function loggedInBackendUserIds(): number[] {
        return query('SELECT DISTINCT ses_userid FROM be_sessions WHERE ses_userid > 0').map(Number);
    }

    function identityParents(identifier: string): number[] {
        return query(`SELECT parentid FROM tx_oauth2_beuser_provider_configuration WHERE identifier = ${quote(identifier)} ORDER BY uid`).map(Number);
    }

    test('A2: an unverified email does not link the identity to the existing editor', async ({ page }) => {
        query("DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = 'be-unlinked'");

        await startBackendOAuth2Login(page, 'mock-link');
        await mockLogin(page, 'be-unlinked');

        await expectBackendLoginFailed(page);
        expect(loggedInBackendUserIds()).toEqual([]);
        expect(countBackendIdentities('mock-link', 'be-unlinked')).toBe(0);
    });

    test('A2: a verified email links the identity to the existing editor once', async ({ page }) => {
        query("DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = 'be-verified'");

        for (let login = 0; login < 2; login++) {
            await page.context().clearCookies();
            await startBackendOAuth2Login(page, 'mock-link');
            await mockLogin(page, 'be-verified');
            await expectBackendLoggedIn(page, 'Editor verified');
        }

        expect(loggedInBackendUserIds()).toEqual([12]);
        expect(countBackendIdentities('mock-link', 'be-verified')).toBe(1);
    });

    test('a missing email_verified claim does not link the identity of an untrusted provider', async ({ page }) => {
        query("DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = 'be-noclaim'");

        await startBackendOAuth2Login(page, 'mock-link');
        await mockLogin(page, 'be-noclaim');

        await expectBackendLoginFailed(page);
        expect(loggedInBackendUserIds()).toEqual([]);
        expect(identityParents('be-noclaim')).toEqual([]);
    });

    test('a missing email_verified claim links the identity of a trusted provider once', async ({ page }) => {
        query("DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = 'be-noclaim'");

        for (let login = 0; login < 2; login++) {
            await page.context().clearCookies();
            await startBackendOAuth2Login(page, 'mock-trusted');
            await mockLogin(page, 'be-noclaim');
            await expectBackendLoggedIn(page, 'Editor no claim');
        }

        expect(loggedInBackendUserIds()).toEqual([16]);
        expect(identityParents('be-noclaim')).toEqual([16]);
    });

    test('A2b: the username and email of an admin do not log the identity in as admin', async ({ page }) => {
        query("DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = 'be-admin-email'");

        await startBackendOAuth2Login(page, 'mock-link');
        await mockLogin(page, 'be-admin-email');

        await expectBackendLoginFailed(page);
        expect(loggedInBackendUserIds()).toEqual([]);
        expect(queryOne("SELECT realName FROM be_users WHERE username = 'admin'")).not.toBe('Mallory');
        expect(countBackendIdentities('mock-link', 'be-admin-email')).toBe(0);
    });

    test('A3: a linked user disabled in TYPO3 stays disabled and is not logged in', async ({ page }) => {
        query('UPDATE be_users SET disable = 1 WHERE uid = 14');

        await startBackendOAuth2Login(page, 'mock-link');
        await mockLogin(page, 'be-disabled');

        await expectBackendLoginFailed(page);
        expect(loggedInBackendUserIds()).toEqual([]);
        expect(queryOne('SELECT disable FROM be_users WHERE uid = 14')).toBe('1');
        expect(countBackendIdentities('mock-link', 'be-disabled')).toBe(1);
    });

    test('A3: duplicate identity rows of one user still log in without a new row', async ({ page }) => {
        await startBackendOAuth2Login(page, 'mock-link');
        await mockLogin(page, 'be-duplicate');

        await expectBackendLoggedIn(page, 'BE duplicate');
        expect(loggedInBackendUserIds()).toEqual([15]);
        expect(identityParents('be-duplicate')).toEqual([15, 15]);
    });
});

test.describe('Backend self-linking after a password login', () => {
    test.describe.configure({ mode: 'serial' });

    const cases = [
        { title: 'an editor of an untrusted provider without email_verified', persona: 'be-self', username: 'editor-self', realName: 'Editor self', uid: 17 },
        { title: 'an administrator', persona: 'be-admin-self', username: 'admin-self', realName: 'Admin self', uid: 18 },
    ];

    for (const { title, persona, username, realName, uid } of cases) {
        test(`${title} links the provider in the user settings and then logs in with it`, async ({ page, browser }) => {
            query(`DELETE FROM tx_oauth2_beuser_provider_configuration WHERE identifier = ${quote(persona)}`);

            // The login matcher refuses this account
            await startBackendOAuth2Login(page, 'mock-link');
            await mockLogin(page, persona);
            await expectBackendLoginFailed(page);
            expect(countBackendIdentities('mock-link', persona)).toBe(0);

            await loginToBackendWithPassword(page, username, 'Passw0rd!');
            await expectBackendLoggedIn(page, realName);
            await linkProviderInUserSettings(page, 'mock-link', persona);
            expect(query(`SELECT parentid FROM tx_oauth2_beuser_provider_configuration WHERE provider = 'mock-link' AND identifier = ${quote(persona)}`)).toEqual([String(uid)]);

            const ssoContext = await browser.newContext();
            const ssoPage = await ssoContext.newPage();
            await startBackendOAuth2Login(ssoPage, 'mock-link');
            await mockLogin(ssoPage, persona);
            await expectBackendLoggedIn(ssoPage, realName);
            await ssoContext.close();
            expect(countBackendIdentities('mock-link', persona)).toBe(1);
        });
    }
});
