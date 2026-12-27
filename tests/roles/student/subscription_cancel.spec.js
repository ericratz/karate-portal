// @ts-check
// Tests for student/subscription_cancel.php.
// The endpoint cancels a student's active PayPal subscription, but only from the
// submitted form: a plain link carries no CSRF token, so it must do nothing.
const { test, expect } = require('@playwright/test');
const { BASE, AUTH } = require('../../helpers');

// ── UNAUTHENTICATED ───────────────────────────────────────────────────────────

test('subscription_cancel.php redirects unauthenticated users to login', async ({ page }) => {
    await page.goto(BASE + '/student/subscription_cancel.php');
    await page.waitForLoadState('domcontentloaded');
    expect(page.url()).toContain('login.php');
});

// ── AUTHENTICATED — NO ACTIVE SUBSCRIPTION ───────────────────────────────────

test.describe('subscription_cancel — student with no active subscription', () => {
    test.use({ storageState: AUTH.student });

    test('opening it as a link cancels nothing', async ({ page }) => {
        await page.goto(BASE + '/student/subscription_cancel.php');
        await page.waitForLoadState('domcontentloaded');
        expect(page.url()).toContain('profile_edit.php');
        expect(page.url()).not.toContain('autopay=');
    });

    test('the submitted form redirects to profile_edit?autopay=cancelled', async ({ page }) => {
        await page.goto(BASE + '/student/profile_edit.php');
        await Promise.all([
            page.waitForURL(/autopay=cancelled/, { waitUntil: 'domcontentloaded' }),
            page.evaluate(() => {
                const form = document.createElement('form');
                form.method = 'post';
                form.action = 'subscription_cancel.php';
                const token = /** @type {Element} */ (document.querySelector('input[name="csrf_token"]'));
                form.append(token.cloneNode());
                document.body.append(form);
                form.submit();
            }),
        ]);
        expect(page.url()).toContain('profile_edit.php');
    });
});

// ── ACCESS CONTROL — WRONG ROLE ───────────────────────────────────────────────

test.describe('subscription_cancel — admin role cannot reach student endpoint', () => {
    test.use({ storageState: AUTH.admin });

    test('admin GET subscription_cancel.php redirects away (not student dashboard)', async ({ page }) => {
        await page.goto(BASE + '/student/subscription_cancel.php');
        await page.waitForLoadState('domcontentloaded');
        // Admin role has no student row, so the PHP finds no student_id and redirects to index.php
        expect(page.url()).not.toContain('subscription_cancel.php');
    });
});
