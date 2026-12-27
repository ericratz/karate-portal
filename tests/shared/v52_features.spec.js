// @ts-check
// V5.2: waiver address carry-over, payment deletion, exemption warnings,
// remembered roster filters, and the grading chart's grader / equivalent level /
// kata fields. Runs against its own freshly created people, so it cannot
// disturb the fixture students other specs share.
const { test, expect } = require('@playwright/test');
const { login, assertNoPhpErrors, BASE, AUTH } = require('../helpers');

test.describe.configure({ mode: 'serial' });

const TS = Date.now();
const FAMILY_USER = `v52fam${TS}`;
const FAMILY_PASS = 'TestPass1!';
const STREET = '742 Evergreen "Terrace"';
const CSZ = 'Orem, UT 84058';

let studentId = 0;  // created by the admin, no login
let familyId = 0;   // registered online, has a login

/**
 * Call an api/v1 endpoint with the page's own session.
 * @param {import('@playwright/test').Page} page
 * @param {string} path
 * @param {Record<string, unknown>} [body] POST when given, GET otherwise
 */
async function api(page, path, body) {
    const res = await page.evaluate(async ({ base, path, body }) => {
        const me = await (await fetch(base + '/me.php')).json();
        const r = await fetch(base + path, body ? {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.data.csrf_token },
            body: JSON.stringify(body),
        } : undefined);
        return { status: r.status, json: await r.json() };
    }, { base: BASE + '/api/v1', path, body });
    expect(res.status, JSON.stringify(res.json)).toBe(200);
    return res.json.data;
}

/** @param {import('@playwright/test').Page} page */
async function studentType(page) {
    return (await api(page, `/admin/student_edit.php?id=${studentId}`)).student.student_type;
}

test.beforeAll(async ({ browser }) => {
    test.setTimeout(30000);
    const admin = await browser.newPage({ storageState: AUTH.admin });
    await admin.goto(BASE + '/admin/security.php');
    studentId = (await api(admin, '/admin/student_edit.php', {
        action: 'add_student', first_name: 'Vfive', last_name: `Two${TS}`,
        account_type: 'student', phone: '801-555-0142', date_of_birth: '1968-11-09',
        street_address: STREET, city_state_zip: CSZ,
    })).id;
    await admin.close();

    // Explicitly logged out: a new context would otherwise inherit the session of
    // whichever describe block this hook runs for, and register.php redirects.
    const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const page = await ctx.newPage();
    await page.goto(BASE + '/register.php');
    // Different name and birth date from the student above (and both differ
    // from the people other specs register), or registration offers
    // to link the records instead of creating an account
    await page.fill('input[name="first_name"]', 'Kaito');
    await page.fill('input[name="last_name"]', `Family${TS}`);
    await page.fill('input[name="date_of_birth"]', '1985-07-21');
    await page.fill('input[name="email"]', `${FAMILY_USER}@test.com`);
    await page.fill('input[name="username"]', FAMILY_USER);
    await page.fill('input[name="password"]', FAMILY_PASS);
    await page.fill('input[name="confirm"]', FAMILY_PASS);
    await page.click('button:has-text("Next")');
    await page.click('button:has-text("Create Account")');
    await page.waitForURL(/\/student\//, { waitUntil: 'domcontentloaded' });
    familyId = (await api(page, '/me.php')).own_student_id;
    expect(familyId).toBeGreaterThan(0);
    await ctx.close();
});

// ── WAIVER ADDRESS ───────────────────────────────────────────────────────────

test.describe('admin', () => {
    test.use({ storageState: AUTH.admin });

    test('a new waiver starts with the address from the student record', async ({ page }) => {
        await page.goto(BASE + `/admin/waiver_view.php?student_id=${studentId}`);
        await assertNoPhpErrors(page, 'new waiver');
        await expect(page.locator('input[name="street_address"]')).toHaveValue(STREET);
        await expect(page.locator('input[name="city_state_zip"]')).toHaveValue(CSZ);
        await expect(page.locator('input[name="cell_phone"]')).toHaveValue('801-555-0142');
        await expect(page.locator('input[name="mailing_address"]')).toHaveValue('');
    });

    test('a saved waiver keeps what it says, and blanks show the student record', async ({ page }) => {
        await page.goto(BASE + `/admin/waiver_view.php?student_id=${studentId}`);
        await page.fill('input[name="street_address"]', '');
        await page.fill('input[name="city_state_zip"]', 'Provo, UT 84601');
        await page.click('button:has-text("Save Waiver")');
        await expect(page.getByText('Waiver saved successfully')).toBeVisible();
        await expect(page.locator('input[name="street_address"]')).toHaveValue(STREET);
        await expect(page.locator('input[name="city_state_zip"]')).toHaveValue('Provo, UT 84601');
    });

    // ── PAYMENTS ─────────────────────────────────────────────────────────────

    test('a payment can be deleted without pressing Edit, and the student stays a student', async ({ page }) => {
        await page.goto(BASE + '/admin/security.php');
        await api(page, '/admin/payments.php', {
            action: 'record', student_id: studentId, amount: '30',
            payment_type: 'monthly_tuition', payment_method: 'paypal', notes: `Wrong person ${TS}`,
        });
        expect(await studentType(page)).toBe('student');

        await page.goto(BASE + `/admin/app.php#/admin/payments?student_id=${studentId}`);
        const row = page.locator('#paymentsTable tbody tr').filter({ hasText: `Wrong person ${TS}` });
        const del = row.getByRole('button', { name: 'Delete payment' });
        await expect(del).toBeVisible();
        // The Edit column still waits for the Edit toggle
        await expect(row.locator('.toggle-edit-row-btn')).toBeHidden();

        let message = '';
        page.once('dialog', (d) => { message = d.message(); void d.dismiss(); });
        await del.click();
        await expect(row).toBeVisible();
        expect(message).toContain('Monthly Tuition');
        expect(message).toContain('$30.00');
        expect(message).toContain('does not refund');

        page.once('dialog', (d) => void d.accept());
        await del.click();
        await expect(page.getByText('Payment deleted.')).toBeVisible();
        await expect(row).toHaveCount(0);

        // Regression: this used to turn a student with no registration payment
        // on record into a guest.
        expect(await studentType(page)).toBe('student');
    });

    test('the student editor offers the same delete button', async ({ page }) => {
        await page.goto(BASE + '/admin/security.php');
        await api(page, '/admin/student_edit.php', {
            action: 'add_payment', id: studentId, amount: '30',
            payment_type: 'monthly_tuition', payment_method: 'cash',
        });
        await page.goto(BASE + `/admin/app.php#/admin/student-edit?id=${studentId}`);
        const rows = page.locator('#payTable tr.pay-data-row');
        await expect(rows).toHaveCount(1);
        page.once('dialog', (d) => void d.accept());
        await rows.getByRole('button', { name: 'Delete payment' }).click();
        await expect(page.locator('#pay-card')).toContainText('No payments on record');
        expect(await studentType(page)).toBe('student');
    });

    test('deleting the only registration payment still reverts to guest', async ({ page }) => {
        await page.goto(BASE + '/admin/security.php');
        await api(page, '/admin/student_edit.php', {
            action: 'add_payment', id: studentId, amount: '20',
            payment_type: 'registration', payment_method: 'cash',
        });
        const { payments } = await api(page, `/admin/student_edit.php?id=${studentId}`);
        await api(page, '/admin/payments.php', { action: 'delete', id: payments[0].id });
        expect(await studentType(page)).toBe('guest');
    });

    // ── ROSTER FILTERS ───────────────────────────────────────────────────────

    test('admin roster remembers its dropdowns after visiting another page', async ({ page }) => {
        await page.goto(BASE + '/admin/app.php#/admin/roster');
        await page.selectOption('#filterStatus', 'active');
        await page.fill('#rosterSearch', 'a');
        await page.locator('nav a[href*="/instructor/classes"]').first().click();
        await expect(page.locator('#rosterSearch')).toHaveCount(0);
        await page.locator('nav a[href*="/admin/roster"]').first().click();
        await expect(page.locator('#filterStatus')).toHaveValue('active');
        await expect(page.locator('#rosterSearch')).toHaveValue('');
        await expect(page.locator('tbody tr[data-status="inactive"]:visible')).toHaveCount(0);

        // Still there after a full reload, and one click clears it
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(page.locator('#filterStatus')).toHaveValue('active');
        await page.click('#clearRosterFilters');
        await expect(page.locator('#filterStatus')).toHaveValue('');
        await expect(page.locator('#clearRosterFilters')).toHaveCount(0);
    });
});

// ── GRADING CHART ────────────────────────────────────────────────────────────

test.describe('instructor', () => {
    test.use({ storageState: AUTH.instructor });

    test('instructor roster remembers its dropdowns too', async ({ page }) => {
        await page.goto(BASE + '/instructor/app.php#/instructor/roster');
        await page.selectOption('#filterStatus', 'active');
        await page.goto(BASE + '/instructor/app.php#/instructor/attendance');
        await expect(page.locator('#rosterSearch')).toHaveCount(0);
        await page.goto(BASE + '/instructor/app.php#/instructor/roster');
        await expect(page.locator('#filterStatus')).toHaveValue('active');
    });

    test('Testing For always resets the katas, which are hidden for 10th and 9th Kyu', async ({ page }) => {
        await page.goto(BASE + `/instructor/app.php#/instructor/belt-test-edit?student_id=${studentId}`);
        const rank = page.locator('#chartRankSelect');
        await expect(page.locator('#graderName')).toHaveValue('Noji Ratzlaff');

        // Unranked adult → 8th Kyu
        await expect(page.locator('#kataChosen')).toHaveText('Heian Shodan');
        await rank.selectOption({ label: '3rd Kyu — Brown Belt' });
        await expect(page.locator('#kataChosen')).toHaveText('Tekki Shodan');
        // The rank's own choices are offered first, everything else after
        await expect(page.locator('#kataSelect optgroup').first()).toHaveAttribute('label', 'For the 3rd Kyu test');
        await expect(page.locator('#kataSelect optgroup').first().locator('option')).toHaveCount(8);
        await expect(page.locator('#kataSelect option')).toHaveCount(17); // 16 left + the prompt

        await rank.selectOption({ label: '9th Kyu — Yellow Belt with White Stripe' });
        await expect(page.locator('#kataSection')).toBeHidden();

        await rank.selectOption({ label: '1st Dan — Black Belt (Shodan)' });
        await expect(page.locator('#kataChosen > span')).toHaveText(['Tekki Shodan', 'Kanku Dai']);
        await page.getByRole('button', { name: 'Remove Kanku Dai' }).click();
        await page.selectOption('#kataSelect', 'Empi');
        await expect(page.locator('#kataChosen > span')).toHaveText(['Tekki Shodan', 'Empi']);
        // Edited katas are still replaced when the rank changes again
        await rank.selectOption({ label: '1st Kyu — Brown Belt' });
        await expect(page.locator('#kataChosen > span')).toHaveText(['Bassai Dai']);
    });

    test('a test saves its grader, katas and equivalent level without awarding that level', async ({ page }) => {
        await page.goto(BASE + `/instructor/app.php#/instructor/belt-test-edit?student_id=${familyId}`);
        await page.locator('#chartRankSelect').selectOption({ label: '3rd Kyu — Brown Belt' });
        await page.selectOption('#kataSelect', 'Empi');
        await page.fill('#graderName', 'Guest Grader');
        await page.selectOption('#equivalentRank', { label: '1st Kyu — Brown Belt' });
        await page.fill('#chartNotes', `V52 chart ${TS}`);
        for (const [id, v] of [['r_kata_form', '15'], ['r_kata_eff', '20'], ['r_basics_form', '15'],
            ['r_basics_eff', '20'], ['r_kumite_form', '10']]) await page.fill(`#${id}`, v); // 80 = pass
        await page.click('button:has-text("Record Test")');

        const row = page.locator('#beltTestsTable tbody tr').filter({ hasText: `V52 chart ${TS}` });
        await expect(row).toContainText('Kata: Tekki Shodan, Empi');
        await expect(row).toContainText('Grader: Guest Grader');
        await expect(row).toContainText('Level: 1st Kyu');

        const profile = await api(page, `/instructor/student.php?id=${familyId}`);
        expect(profile.ranks.map((/** @type {{kyu_dan: string}} */ r) => r.kyu_dan)).toEqual(['3rd Kyu']);

        // The next chart shows what the student has already been tested on
        await page.goto(BASE + `/instructor/app.php#/instructor/belt-test-edit?student_id=${familyId}`);
        await expect(page.locator('#priorKatas')).toHaveText('Already tested on: Tekki Shodan, Empi');
    });

    test('the server drops unknown katas and rejects an unknown equivalent rank', async ({ page }) => {
        await page.goto(BASE + '/instructor/app.php#/instructor/belt-tests');
        await expect(page.locator('#beltTestsTable')).toBeVisible();
        const base = { action: 'save', student_id: studentId, test_date: '2026-01-05', rank_id: 8, chart_type: 'regular' };
        const { test_id } = await api(page, '/instructor/belt_test_edit.php', { ...base, katas: ['Nonsense', 'Jion'] });
        const { tests } = await api(page, `/instructor/belt_tests.php?student_id=${studentId}`);
        expect(tests.find((/** @type {{id: number}} */ t) => t.id === test_id).katas).toEqual(['Jion']);
        await api(page, '/instructor/belt_tests.php', { action: 'delete', id: test_id });
        await expect(api(page, '/instructor/belt_test_edit.php', { ...base, equivalent_rank_id: 9999 }))
            .rejects.toThrow(/Unknown rank/);
    });
});

test('an admin can reopen and change the chart details', async ({ browser }) => {
    const page = await browser.newPage({ storageState: AUTH.admin });
    await page.goto(BASE + `/instructor/app.php#/instructor/belt-tests?student_id=${familyId}`);
    await page.locator('#beltTestsTable a:has-text("Edit")').click();
    await expect(page.locator('#graderName')).toHaveValue('Guest Grader');
    await expect(page.locator('#equivalentRank')).toHaveValue('10');
    await expect(page.locator('#kataChosen > span')).toHaveText(['Tekki Shodan', 'Empi']);
    // This test's own katas are not "already tested"
    await expect(page.locator('#priorKatas')).toHaveText('No katas recorded on other tests.');
    await page.selectOption('#kataSelect', 'Jion');
    await page.click('button:has-text("Save Changes")');
    await expect(page.locator('body')).toContainText('Kata: Tekki Shodan, Empi, Jion');
    await page.close();
});

test('undoing a pass takes the rank back', async ({ browser }) => {
    const page = await browser.newPage({ storageState: AUTH.admin });
    await page.goto(BASE + '/admin/security.php');
    const chart = { action: 'save', student_id: studentId, test_date: '2026-02-03', chart_type: '' };
    const ranks = async () => (await api(page, `/admin/student_edit.php?id=${studentId}`)).ranks
        .map((/** @type {{kyu_dan: string}} */ r) => r.kyu_dan);

    const { test_id: id } = await api(page, '/instructor/belt_test_edit.php', { ...chart, rank_id: 3, score_manual: '100' });
    expect(await ranks()).toEqual(['8th Kyu']);

    // Through the real form: 100 → 75
    await page.goto(BASE + `/admin/app.php#/instructor/belt-test-edit?id=${id}`);
    await page.fill('#scoreManual', '75');
    await page.click('button:has-text("Save Changes")');
    await expect(page.locator('.alert-success').filter({ hasText: 'Saved.' })).toBeVisible();
    expect(await ranks()).toEqual([]);

    // Passing again, then correcting the rank: only the new one remains
    await api(page, '/instructor/belt_test_edit.php', { ...chart, id, rank_id: 3, score_manual: '90' });
    await api(page, '/instructor/belt_test_edit.php', { ...chart, id, rank_id: 4, score_manual: '90' });
    expect(await ranks()).toEqual(['7th Kyu']);

    // Deleting the test takes its rank along
    await api(page, '/instructor/belt_tests.php', { action: 'delete', id });
    expect(await ranks()).toEqual([]);
    await page.close();
});

// ── FAMILY VIEW ──────────────────────────────────────────────────────────────

test('families see katas and grader but never the equivalent level', async ({ page }) => {
    await login(page, FAMILY_USER, FAMILY_PASS);
    await page.goto(BASE + `/student/app.php#/belt-tests/${familyId}`);
    await expect(page.locator('tbody tr').first()).toContainText('Kata: Tekki Shodan, Empi, Jion');
    await expect(page.locator('tbody tr').first()).toContainText('Grader: Guest Grader');
    await expect(page.locator('body')).not.toContainText('Level:');
    for (const path of [`/parent/belt_tests.php?student_id=${familyId}`, `/parent/student.php?student_id=${familyId}`]) {
        expect(JSON.stringify(await api(page, path))).not.toContain('equivalent');
    }
});

test('the Pay page warns when somebody is exempt, without blocking', async ({ browser, page }) => {
    await login(page, FAMILY_USER, FAMILY_PASS);
    await page.goto(BASE + `/student/app.php#/pay/${familyId}`);
    const tuition = page.locator('input[aria-label="Monthly Tuition"]');
    await tuition.check();
    await expect(page.locator('.fs-4')).toHaveText('$30.00');
    await expect(page.locator('.exempt-warning')).toHaveCount(0);

    const admin = await browser.newPage({ storageState: AUTH.admin });
    await admin.goto(BASE + '/admin/security.php');
    await api(admin, '/admin/student_edit.php', { action: 'add_waiver', id: familyId, waiver_type: 'monthly_tuition' });
    await admin.close();

    await page.reload({ waitUntil: 'domcontentloaded' });
    await tuition.check();
    await expect(page.locator('.exempt-warning')).toContainText('is exempt from this fee');
    await expect(page.locator('.fs-4')).toHaveText('$30.00');
    // Only the exempt fee is flagged
    await tuition.uncheck();
    await page.locator('input[aria-label="Belt Test Fee"]').check();
    await expect(page.locator('.exempt-warning')).toHaveCount(0);
});
