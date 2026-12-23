import { test, expect, request as apiRequest } from "@playwright/test";
import { randomUUID } from "node:crypto";

const url = process.env.ALMS_STAGING_URL;
const password = process.env.ALMS_BROWSER_OWNER_PASSWORD;
const edge = process.env.ALMS_EDGE_PASSWORD;
const edgeCredentials = { username: "review", password: edge ?? "" };

test.use({ ignoreHTTPSErrors: true, httpCredentials: edgeCredentials });

test("private HTTPS staging: authentication, exact ledger, Urdu print/export and persistent storage", async ({
    page,
    browser,
}) => {
    test.setTimeout(180000);
    test.skip(
        !url || !password || !edge,
        "Only runs on the disposable HTTPS staging stack",
    );
    if (!url || !password || !edge) return;
    const unauthenticated = await apiRequest.newContext({
        ignoreHTTPSErrors: true,
        httpCredentials: {
            username: "not-authorized",
            password: "not-authorized",
        },
    });
    expect((await unauthenticated.get(url + "/")).status()).toBe(401);
    await unauthenticated.dispose();
    await page.goto(url + "/sign-in");
    await page
        .getByLabel("Email", { exact: true })
        .fill("ci-owner@example.test");
    await page.getByLabel("Password", { exact: true }).fill(password);
    await page.getByRole("button", { name: "Sign in", exact: true }).click();
    await expect(
        page.getByRole("heading", { name: "Accounts dashboard" }),
    ).toBeVisible();
    const cookies = await page.context().cookies();
    const session = cookies.find((c) => c.name === "alms_session");
    expect(session?.secure).toBe(true);
    expect(session?.httpOnly).toBe(true);
    expect(session?.sameSite).toBe("Lax");
    const csrf = cookies.find((c) => c.name === "XSRF-TOKEN");
    expect(csrf?.secure).toBe(true);
    const headers = {
        Origin: url,
        Accept: "application/json",
        "X-XSRF-TOKEN": decodeURIComponent(csrf!.value),
    };
    const get = (path: string) => page.request.get(url + path, { headers });
    const mutate = (path: string, data: unknown, method = "POST") =>
        page.request.fetch(url + path, {
            method,
            headers,
            data: data as Record<string, unknown>,
        });
    const health = await get("/api/v1/health");
    expect(health.status()).toBe(200);
    expect((await health.json()).data.status).toBe("ready");
    const notFound = await get("/api/v1/not-a-route");
    expect(notFound.status()).toBe(404);
    expect((await notFound.json()).code).toBe("not_found");
    const missingToken = await page.request.patch(url + "/api/v1/settings", {
        headers: { Origin: url, Accept: "application/json" },
        data: { display_name: "Must not change" },
    });
    expect(missingToken.status()).toBe(419);
    const logo = Buffer.from(
        "iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR4nGMQi/DEihiGlgQA1Actwc2VA1YAAAAASUVORK5CYII=",
        "base64",
    );

    if (process.env.ALMS_STAGING_RECHECK === "1") {
        const docs = await get(
            "/api/v1/invoices?search=STAGE-DEMO&as_of=2020-01-02",
        );
        expect(docs.status()).toBe(200);
        const doc = (await docs.json()).data[0];
        expect(doc.due).toBe("60000.00");
        const settings = await get("/api/v1/settings");
        expect((await settings.json()).data.document_language).toBe("ur");
        const saved = await get("/api/v1/settings/logo");
        expect(saved.status()).toBe(200);
        expect(saved.headers()["content-type"]).toContain("image/png");
        const pdf = await get(
            "/api/v1/invoices/" + doc.id + "/pdf?as_of=2020-01-02",
        );
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()["content-language"]).toBe("ur");
        expect((await pdf.body()).subarray(0, 5).toString()).toBe("%PDF-");
        console.log(
            "Restart persistence verified: document, exact remaining due, current logo and Urdu preference.",
        );
        return;
    }

    const settings = await mutate(
        "/api/v1/settings",
        { document_language: "ur" },
        "PATCH",
    );
    expect(settings.status()).toBe(200);
    const upload = await page.request.post(url + "/api/v1/settings/logo", {
        headers,
        multipart: {
            logo: {
                name: "stage-logo.png",
                mimeType: "image/png",
                buffer: logo,
            },
        },
    });
    expect(upload.status()).toBe(200);
    const party = await mutate("/api/v1/parties", {
        name: "Fictional staging customer",
        customer: true,
        supplier: false,
        due_terms_days: 30,
        idempotency_key: randomUUID(),
    });
    expect(party.status()).toBe(201);
    const partyId = (await party.json()).data.id;
    const account = await mutate("/api/v1/accounts", {
        name: "Fictional staging bank",
        code: "stage-bank",
        kind: "bank",
        idempotency_key: randomUUID(),
    });
    expect(account.status()).toBe(201);
    const accountId = (await account.json()).data.id;
    const draft = await mutate("/api/v1/invoices", {
        kind: "invoice",
        direction: "ar",
        party_id: partyId,
        business_date: "2020-01-01",
        due_date: "2020-01-31",
        items: [
            {
                description: "Fictional services",
                quantity: "1",
                unit_price: "100000",
            },
        ],
        reference: "STAGE-DEMO",
        idempotency_key: randomUUID(),
    });
    expect(draft.status()).toBe(201);
    const doc = (await draft.json()).data;
    expect(
        (
            await mutate("/api/v1/invoices/" + doc.id + "/post", {
                idempotency_key: randomUUID(),
                revision: doc.revision,
            })
        ).status(),
    ).toBe(200);
    const receipt = await mutate("/api/v1/payments", {
        direction: "ar",
        party_id: partyId,
        cash_account_id: accountId,
        date: "2020-01-02",
        amount: "40000",
        method: "bank_transfer",
        allocations: [{ obligation_id: doc.id, amount: "40000" }],
        idempotency_key: randomUUID(),
    });
    expect(receipt.status()).toBe(201);
    const detail = await get(
        "/api/v1/invoices/" + doc.id + "?as_of=2020-01-02",
    );
    expect((await detail.json()).data.due).toBe("60000.00");
    const print = await get(
        "/api/v1/invoices/" + doc.id + "/print?as_of=2020-01-02",
    );
    expect(print.headers()["content-language"]).toBe("ur");
    expect(await print.text()).toContain("فروخت کی انوائس");
    const pdf = await get(
        "/api/v1/invoices/" + doc.id + "/pdf?as_of=2020-01-02",
    );
    expect(pdf.status()).toBe(200);
    expect((await pdf.body()).subarray(0, 5).toString()).toBe("%PDF-");
    const receiptId = (await receipt.json()).data.id;
    const receiptPrint = await get("/api/v1/payments/" + receiptId + "/print");
    expect(receiptPrint.status()).toBe(200);
    expect(receiptPrint.headers()["content-language"]).toBe("ur");
    expect(await receiptPrint.text()).toContain("وصولی کا واؤچر");
    const receiptPdf = await get("/api/v1/payments/" + receiptId + "/pdf");
    expect(receiptPdf.status()).toBe(200);
    expect(receiptPdf.headers()["content-language"]).toBe("ur");
    expect((await receiptPdf.body()).subarray(0, 5).toString()).toBe("%PDF-");
    await page.getByTestId("language-ur").click();
    await expect(page.locator("html")).toHaveAttribute("lang", "ur");
    expect(
        (
            await mutate(
                "/api/v1/settings",
                { document_language: "en" },
                "PATCH",
            )
        ).status(),
    ).toBe(200);
    const english = await get("/api/v1/payments/" + receiptId + "/print");
    expect(english.headers()["content-language"]).toBe("en");
    expect(await english.text()).toContain("RECEIPT VOUCHER");
    expect(
        (
            await mutate(
                "/api/v1/settings",
                { document_language: "ur" },
                "PATCH",
            )
        ).status(),
    ).toBe(200);
    await page.getByTestId("language-en").click();
    const report = await get("/api/v1/reports/receivables?to=2020-01-02");
    expect(report.status()).toBe(200);
    const snapshot = (await report.json()).data;
    expect(snapshot.totals.Outstanding).toBe("60000.00");
    const exportResult = await mutate("/api/v1/exports", {
        report: "receivables",
        format: "xlsx",
        to: "2020-01-02",
        snapshot_hash: snapshot.snapshot_hash,
    });
    expect(exportResult.status()).toBe(201);
    const exportId = (await exportResult.json()).data.id;
    const download = await get("/api/v1/exports/" + exportId + "/download");
    expect(download.status()).toBe(200);
    expect((await download.body()).subarray(0, 2).toString()).toBe("PK");
    await page.goto(url + "/reports");
    await page.reload();
    await expect(
        page.getByRole("heading", { name: "Reports", exact: true }),
    ).toBeVisible();
    expect(new URL(page.url()).origin).toBe(url);

    const viewerEmail = randomUUID() + "@example.test";
    const viewerPassword = randomUUID() + "!T";
    expect(
        (
            await mutate("/api/v1/users", {
                name: "Staging viewer",
                email: viewerEmail,
                role: "viewer",
                password: viewerPassword,
            })
        ).status(),
    ).toBe(201);
    const context = await browser.newContext({
        ignoreHTTPSErrors: true,
        httpCredentials: edgeCredentials,
    });
    try {
        const viewer = await context.newPage();
        await viewer.goto(url + "/sign-in");
        await viewer.getByLabel("Email", { exact: true }).fill(viewerEmail);
        await viewer
            .getByLabel("Password", { exact: true })
            .fill(viewerPassword);
        await viewer
            .getByRole("button", { name: "Sign in", exact: true })
            .click();
        await expect(
            viewer.getByRole("heading", { name: "Accounts dashboard" }),
        ).toBeVisible();
        expect(
            (
                await viewer.request.get(
                    url + "/api/v1/invoices/" + doc.id + "/pdf",
                    { headers: { Origin: url, Accept: "application/json" } },
                )
            ).status(),
        ).toBe(403);
        await viewer.getByRole("button", { name: "Workspace menu" }).click();
        await viewer.getByRole("menuitem", { name: "Sign out" }).click();
        await expect(viewer).toHaveURL(/\/sign-in$/);
        expect(
            (
                await viewer.request.get(url + "/api/v1/me", {
                    headers: { Origin: url, Accept: "application/json" },
                })
            ).status(),
        ).toBe(401);
    } finally {
        await context.close();
    }
    console.log(
        "HTTPS staging verified: secure cookies, CSRF, protected deep links, exact ledger, PDF/XLSX, viewer restriction and logout.",
    );
});
