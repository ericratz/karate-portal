// @ts-check
// V5.2 bug fixes that show up in the browser: who may claim a record at
// sign-up, roles that must not change by themselves, sessions that end when a
// login is switched off, and the editors that used to crash or lose data.
// The rules underneath are covered by PHPUnit; this checks they are wired up.
// Every person here is created by the spec, so shared fixtures stay untouched.
const { test, expect } = require('@playwright/test');
const { assertNoPhpErrors, BASE, AUTH } = require('../helpers');

test.describe.configure({ mode: 'serial' });

const TS = Date.now();
const PASS = 'TestPass1!';
const LOGGED_OUT = { cookies: [], origins: [] };

/** @type {Record<string, number>} */
const ids = {};

/**
 * Call an endpoint with the page's own session.
 * @param {import('@playwright/test').Page} page
 * @param {string} path
 * @param {Record<string, unknown>} [body] POST when given, GET otherwise
 * @returns {Promise<{status: number, json: any}>}
 */
function call(page, path, body) {
    return page.evaluate(async ({ base, path, body }) => {
        const me = await (await fetch(base + '/api/v1/me.php')).json();
        const r = await fetch(base + path, body ? {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.data?.csrf_token ?? '' },
            body: JSON.stringify(body),
        } : undefined);
        const text = await r.text();
        try { return { status: r.status, json: JSON.parse(text) }; } catch { return { status: r.status, json: text }; }
    }, { base: BASE, path, body });
}

/** The same, for calls that must succeed. @param {import('@playwright/test').Page} page @param {string} path @param {Record<string, unknown>} [body] */
async function ok(page, path, body) {
    const res = await call(page, '/api/v1' + path, body);
    expect(res.status, JSON.stringify(res.json)).toBe(200);
    expect(typeof res.json, String(res.json)).toBe('object');
    return res.json.data;
}

/** @param {import('@playwright/test').Page} page @param {Record<string, string>} extra */
async function addStudent(page, extra) {
    return (await ok(page, '/admin/student_edit.php', { action: 'add_student', account_type: 'student', ...extra })).id;
}

/** Fill in the sign-up form. @param {import('@playwright/test').Page} page @param {string} first @param {string} last @param {string} dob @param {string} username */
async function signUp(page, first, last, dob, username) {
    await page.goto(BASE + '/register.php');
    await page.fill('input[name="first_name"]', first);
    await page.fill('input[name="last_name"]', last);
    await page.fill('input[name="date_of_birth"]', dob);
    await page.fill('input[name="email"]', `${username}@test.com`);
    await page.fill('input[name="username"]', username);
    await page.fill('input[name="password"]', PASS);
    await page.fill('input[name="confirm"]', PASS);
    await page.click('button:has-text("Next")');
}

/** @type {import('@playwright/test').Page} */
let admin;
/** @type {import('@playwright/test').BrowserContext} */
let sensei;

test.beforeAll(async ({ browser }) => {
    admin = await browser.newPage({ storageState: AUTH.admin });
    await admin.goto(BASE + '/admin/security.php');
    ids.instructor = await addStudent(admin, { first_name: 'Ryo', last_name: `Sensei${TS}`, date_of_birth: '1959-02-03', account_type: 'instructor' });
    ids.plain  = await addStudent(admin, { first_name: 'Mika', last_name: `Plain${TS}`, date_of_birth: '1977-04-19' });
    ids.parent = await addStudent(admin, { first_name: 'Sora', last_name: `Parent${TS}`, date_of_birth: '1971-08-23', account_type: 'parent' });
    sensei = await browser.newContext({ storageState: LOGGED_OUT });
});

test.afterAll(async () => {
    await admin.close();
    await sensei.close();
});

test('sign-up refuses a record that was not offered', async ({ browser }) => {
    const ctx = await browser.newContext({ storageState: LOGGED_OUT });
    const page = await ctx.newPage();
    await signUp(page, 'Mika', `Plain${TS}`, '1977-04-19', `mika${TS}`);
    await expect(page.locator('.match-card')).toHaveCount(1);
    await page.locator('.match-card').click();
    // What a tampered form would send: somebody else's record
    await page.evaluate((id) => {
        /** @type {HTMLInputElement} */ (document.getElementById('selStudentId')).value = String(id);
    }, ids.instructor);
    await page.click('#continueBtn');
    await expect(page.locator('.alert-danger')).toContainText('Please select a student record');
    await expect(page.locator('body')).not.toContainText('Ryo');
    await ctx.close();
});

test('an instructor sign-up starts as a guest until an admin confirms it', async () => {
    const page = await sensei.newPage();
    await signUp(page, 'Ryo', `Sensei${TS}`, '1959-02-03', `ryo${TS}`);
    await page.locator('.match-card').click();
    await page.click('#continueBtn');
    await expect(page.locator('#staffClaimNotice')).toContainText('Noji has to confirm');
    await page.click('button:has-text("Yes, this is me")');
    await page.waitForURL(/\/student\//, { waitUntil: 'domcontentloaded' });
    expect((await ok(page, '/me.php')).role).toBe('guest');
    expect((await call(page, '/api/v1/instructor/roster.php')).status).toBe(403);

    await admin.goto(BASE + '/admin/app.php#/admin');
    const row = admin.locator('tr', { hasText: `ryo${TS}` });
    await expect(row.locator('.claim-note')).toContainText(`instructor Ryo Sensei${TS}`);
    await row.getByRole('link', { name: 'Resolve' }).click();
    await expect(admin.locator('#claimWarning')).toContainText('full roster');
    await expect(admin.locator(`input[name="radio_pick"][value="${ids.instructor}"]`)).toBeChecked();
    await admin.click('#confirmBtn');
    await expect(admin.getByText('Accounts linked successfully.')).toBeVisible();

    // No need to sign in again: the new role is there on the next request
    const me = await ok(page, '/me.php');
    expect(me.role).toBe('instructor');
    expect(me.own_student_id).toBe(ids.instructor);
});

test('recording a registration fee leaves a parent a parent', async () => {
    await ok(admin, '/admin/payments.php', {
        action: 'record', student_id: ids.parent, amount: '15', payment_type: 'registration',
        payment_method: 'cash', payment_date: '2026-11-02',
    });
    expect((await ok(admin, `/admin/student_edit.php?id=${ids.parent}`)).student.student_type).toBe('parent');
});

test('clearing the email of somebody with a login saves, and keeps the login', async () => {
    await ok(admin, '/admin/student_edit.php', {
        action: 'update_profile', id: ids.instructor, first_name: 'Ryo', last_name: `Sensei${TS}`,
        account_type: 'instructor', active_override: '1', email: '', registration_date: '2026-01-01',
    });
    const data = await ok(admin, `/admin/student_edit.php?id=${ids.instructor}`);
    expect(data.student.email).toBe('');
    ids.user = data.linked_user.id;
    expect((await ok(admin, `/admin/user_profile.php?id=${ids.user}`)).user.email).toBe(`ryo${TS}@test.com`);
});

test('a deactivated login is signed out on its next request', async () => {
    const page = await sensei.newPage();
    await page.goto(BASE + '/student/profile_edit.php');
    await ok(admin, '/admin/user_profile.php', { action: 'toggle_active', id: ids.user });
    const res = await page.request.get(BASE + '/api/v1/instructor/roster.php');
    expect(res.status()).toBe(401);
    await page.goto(BASE + '/instructor/app.php');
    await expect(page).toHaveURL(/login\.php/);
});

test('PayPal amounts below zero are refused', async ({ browser }) => {
    const ctx = await browser.newContext({ storageState: AUTH.student });
    const page = await ctx.newPage();
    await page.goto(BASE + '/student/profile_edit.php');
    const res = await call(page, '/api/paypal_create.php', {
        items: [{ type: 'monthly_tuition', amount: 30 }, { type: 'other', amount: -29.95 }], total: 0.05,
    });
    expect(res.status).toBe(400);
    expect(res.json.error).toContain('valid amount');
    await ctx.close();
});

test('student editor records a donation and refuses a rank twice', async () => {
    await admin.goto(BASE + `/admin/app.php#/admin/student-edit?id=${ids.plain}`);
    await admin.click('button:has-text("+ Add Payment")');
    const add = admin.locator('#pay-add-box');
    await add.locator('input[name="amount"]').fill('12.50');
    await add.locator('select[name="payment_type"]').selectOption('donation');
    await add.locator('button:has-text("Save")').click();
    await expect(admin.locator('#payTable')).toContainText('Donation');

    for (const n of [1, 2]) {
        await admin.click('button:has-text("+ Record Rank")');
        const box = admin.locator('#rank-add-box');
        await box.locator('select[name="new_rank_id"]').selectOption({ index: 1 });
        await box.locator('button:has-text("Save")').click();
        if (n === 1) await expect(admin.locator('#rankTable tbody tr')).toHaveCount(1);
    }
    await expect(admin.locator('.alert-danger')).toContainText('already has that rank');
    await assertNoPhpErrors(admin, 'student editor');
});

test('somebody with payments cannot be deleted', async () => {
    await ok(admin, '/admin/payments.php', {
        action: 'record', student_id: ids.plain, amount: '30', payment_type: 'monthly_tuition',
        payment_method: 'cash', payment_date: '2026-11-02', month_covered: '2026-11',
    });
    await admin.goto(BASE + '/admin/security.php');
    await admin.goto(BASE + `/admin/app.php#/admin/student-edit?id=${ids.plain}`);
    admin.once('dialog', (d) => d.accept());
    await admin.click('button:has-text("Delete Profile")');
    await expect(admin.locator('.alert-danger')).toContainText('1 payment on record ($30.00)');
    await expect(admin.locator('.alert-danger')).toContainText('Set Inactive');
    expect((await ok(admin, `/admin/student_edit.php?id=${ids.plain}`)).payments).toHaveLength(2);
});

test('saving a sheet keeps a check-in made while it was open', async () => {
    const date = '2019-03-02';
    const rows = async () => (await ok(admin, `/instructor/attendance.php?date=${date}`)).students
        .filter((/** @type {any} */ s) => s.present).map((/** @type {any} */ s) => s.id).sort();

    await admin.goto(BASE + `/instructor/app.php#/instructor/attendance?date=${date}`);
    await admin.locator(`#cb-${ids.plain}`).check();
    await ok(admin, '/instructor/attendance.php', { action: 'save', date, present_ids: [ids.parent], shown_ids: [] });
    await admin.getByRole('button', { name: 'Save Attendance' }).click();
    await expect(admin.getByText('2 present.')).toBeVisible();
    expect(await rows()).toEqual([ids.plain, ids.parent].sort());
    await ok(admin, '/instructor/attendance.php', { action: 'delete_session', date });
});

test('a test fee paid ahead opens the grading chart with Fee Paid ticked', async () => {
    const chart = `/instructor/app.php#/instructor/belt-test-edit?student_id=${ids.parent}`;
    const open = async () => {
        await admin.goto(BASE + '/admin/security.php');
        await admin.goto(BASE + chart);
        await expect(admin.locator('#feePaid')).toBeVisible();
    };
    await open();
    await expect(admin.locator('#feePaid')).not.toBeChecked();

    const { today } = await admin.evaluate(() => ({
        today: new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Denver' }).format(new Date()),
    }));
    await ok(admin, '/admin/payments.php', {
        action: 'record', student_id: ids.parent, amount: '30', payment_type: 'belt_test',
        payment_method: 'paypal', payment_date: today,
    });
    await open();
    await expect(admin.locator('#feePaid')).toBeChecked();
    await admin.click('button:has-text("Record Test")');
    await expect(admin.getByRole('button', { name: 'Save Changes' })).toBeVisible();
    await expect(admin.locator('#feePaid')).toBeChecked();

    // That fee is used up: the next test starts unticked
    await open();
    await expect(admin.locator('#feePaid')).not.toBeChecked();
});
