import { test, expect, request as apiRequest } from "@playwright/test";
import { randomUUID } from "node:crypto";

const url = process.env.ALMS_STAGING_URL;
const password = process.env.ALMS_BROWSER_OWNER_PASSWORD;
const edge = process.env.ALMS_EDGE_PASSWORD;

test("private HTTPS staging API: secure sessions, ledger, Urdu documents, exports and restart persistence", async () => {
    test.setTimeout(180000);
    test.skip(
        !url || !password || !edge,
        "Only runs against the disposable staging stack",
    );
    if (!url || !password || !edge) return;
    const reviewCredentials = { username: "review", password: edge };
    const denied = await apiRequest.newContext({
        ignoreHTTPSErrors: true,
        httpCredentials: {
            username: "not-authorized",
            password: "not-authorized",
        },
    });
    expect((await denied.get(url + "/")).status()).toBe(401);
    await denied.dispose();
    const ctx = await apiRequest.newContext({
        ignoreHTTPSErrors: true,
        httpCredentials: reviewCredentials,
        extraHTTPHeaders: { Origin: url, Accept: "application/json" },
    });
    const sessionHeaders = async () => {
        const csrf = (await ctx.storageState()).cookies.find(
            (c) => c.name === "XSRF-TOKEN",
        );
        expect(csrf?.secure).toBe(true);
        return { "X-XSRF-TOKEN": decodeURIComponent(csrf!.value) };
    };
    try {
        const health = await ctx.get(url + "/api/v1/health");
        expect(health.status()).toBe(200);
        expect((await health.json()).data.status).toBe("ready");
        const html = await ctx.get(url + "/sign-in", {
            headers: { Accept: "text/html" },
        });
        expect(html.status()).toBe(200);
        expect(html.headers()["content-type"]).toContain("text/html");
        expect(await html.text()).toContain("/_nuxt/");
        expect((await ctx.get(url + "/api/v1/me")).status()).toBe(401);
        expect((await ctx.get(url + "/sanctum/csrf-cookie")).status()).toBe(
            204,
        );
        expect(
            (
                await ctx.post(url + "/login", {
                    data: { email: "ci-owner@example.test", password },
                })
            ).status(),
        ).toBe(419);
        const login = await ctx.post(url + "/login", {
            headers: await sessionHeaders(),
            data: { email: "ci-owner@example.test", password },
        });
        expect(login.status()).toBe(204);
        const cookies = (await ctx.storageState()).cookies;
        const session = cookies.find((c) => c.name === "alms_session");
        expect(session?.secure).toBe(true);
        expect(session?.httpOnly).toBe(true);
        expect(session?.sameSite).toBe("Lax");
        const headers = await sessionHeaders();
        const get = (path: string) => ctx.get(url + path);
        const mutate = (path: string, data: unknown, method = "POST") =>
            ctx.fetch(url + path, {
                method,
                headers,
                data: data as Record<string, unknown>,
            });
        expect((await get("/api/v1/me")).status()).toBe(200);
        const missing = await get("/api/v1/not-a-route");
        expect(missing.status()).toBe(404);
        expect((await missing.json()).code).toBe("not_found");
        expect(
            (
                await ctx.patch(url + "/api/v1/settings", {
                    data: { display_name: "Must not change" },
                })
            ).status(),
        ).toBe(419);
        if (process.env.ALMS_STAGING_RECHECK === "1") {
            const docs = await get(
                "/api/v1/invoices?search=STAGE-DEMO&as_of=2020-01-02",
            );
            expect(docs.status()).toBe(200);
            const doc = (await docs.json()).data[0];
            expect(doc.due).toBe("60000.00");
            expect(
                (await (await get("/api/v1/settings")).json()).data
                    .document_language,
            ).toBe("ur");
            const logo = await get("/api/v1/settings/logo");
            expect(logo.status()).toBe(200);
            expect(logo.headers()["content-type"]).toContain("image/png");
            const pdf = await get(
                "/api/v1/invoices/" + doc.id + "/pdf?as_of=2020-01-02",
            );
            expect(pdf.status()).toBe(200);
            expect(pdf.headers()["content-language"]).toBe("ur");
            expect((await pdf.body()).subarray(0, 5).toString()).toBe("%PDF-");
            console.log(
                "Restart persistence verified: invoice, exact remaining due, current logo and Urdu preference.",
            );
            return;
        }
        expect(
            (
                await mutate(
                    "/api/v1/settings",
                    { document_language: "ur" },
                    "PATCH",
                )
            ).status(),
        ).toBe(200);
        const logo = Buffer.from(
            "iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEUlEQVR4nGMQi/DEihiGlgQA1Actwc2VA1YAAAAASUVORK5CYII=",
            "base64",
        );
        const uploaded = await ctx.post(url + "/api/v1/settings/logo", {
            headers,
            multipart: {
                logo: {
                    name: "stage-logo.png",
                    mimeType: "image/png",
                    buffer: logo,
                },
            },
        });
        expect(uploaded.status()).toBe(200);
        const p = await mutate("/api/v1/parties", {
            name: "مثالی staging customer",
            customer: true,
            supplier: false,
            due_terms_days: 30,
            idempotency_key: randomUUID(),
        });
        expect(p.status()).toBe(201);
        const party = (await p.json()).data.id;
        const a = await mutate("/api/v1/accounts", {
            name: "Fictional staging bank",
            kind: "bank",
            code: "stage-bank",
            idempotency_key: randomUUID(),
        });
        expect(a.status()).toBe(201);
        const account = (await a.json()).data.id;
        const draft = await mutate("/api/v1/invoices", {
            kind: "invoice",
            direction: "ar",
            party_id: party,
            business_date: "2020-01-01",
            due_date: "2020-01-31",
            items: [
                {
                    description: "مثالی services",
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
            party_id: party,
            cash_account_id: account,
            date: "2020-01-02",
            amount: "40000",
            method: "bank_transfer",
            allocations: [{ obligation_id: doc.id, amount: "40000" }],
            idempotency_key: randomUUID(),
        });
        expect(receipt.status()).toBe(201);
        const receiptId = (await receipt.json()).data.id;
        expect(
            (
                await (
                    await get(
                        "/api/v1/invoices/" + doc.id + "?as_of=2020-01-02",
                    )
                ).json()
            ).data.due,
        ).toBe("60000.00");
        for (const [path, phrase] of [
            ["/api/v1/invoices/" + doc.id, "فروخت کی انوائس"],
            ["/api/v1/payments/" + receiptId, "وصولی کا واؤچر"],
        ]) {
            const print = await get(path + "/print?as_of=2020-01-02");
            expect(print.status()).toBe(200);
            expect(print.headers()["content-language"]).toBe("ur");
            expect(await print.text()).toContain(phrase!);
            const pdf = await get(path + "/pdf?as_of=2020-01-02");
            expect(pdf.status()).toBe(200);
            expect(pdf.headers()["content-language"]).toBe("ur");
            expect((await pdf.body()).subarray(0, 5).toString()).toBe("%PDF-");
        }
        expect(
            (
                await mutate(
                    "/api/v1/settings",
                    { document_language: "en" },
                    "PATCH",
                )
            ).status(),
        ).toBe(200);
        const english = await ctx.get(
            url + "/api/v1/payments/" + receiptId + "/print",
            { headers: { "X-ALMS-Language": "ur" } },
        );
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
        const report = await get("/api/v1/reports/receivables?to=2020-01-02");
        expect(report.status()).toBe(200);
        const snapshot = (await report.json()).data;
        expect(snapshot.totals.Outstanding).toBe("60000.00");
        const exp = await mutate("/api/v1/exports", {
            report: "receivables",
            format: "xlsx",
            to: "2020-01-02",
            snapshot_hash: snapshot.snapshot_hash,
        });
        expect(exp.status()).toBe(201);
        const exportId = (await exp.json()).data.id;
        const download = await get("/api/v1/exports/" + exportId + "/download");
        expect(download.status()).toBe(200);
        expect((await download.body()).subarray(0, 2).toString()).toBe("PK");
        const deepLink = await ctx.get(url + "/reports", {
            headers: { Accept: "text/html" },
        });
        expect(deepLink.status()).toBe(200);
        expect(deepLink.headers()["content-type"]).toContain("text/html");
        expect(await deepLink.text()).toContain("/_nuxt/");

        const viewerEmail = randomUUID() + "@example.test";
        const viewerPassword = randomUUID() + "!T";
        expect(
            (
                await mutate("/api/v1/users", {
                    name: "Fictional staging viewer",
                    email: viewerEmail,
                    password: viewerPassword,
                    role: "viewer",
                })
            ).status(),
        ).toBe(201);
        const viewer = await apiRequest.newContext({
            ignoreHTTPSErrors: true,
            httpCredentials: reviewCredentials,
            extraHTTPHeaders: { Origin: url, Accept: "application/json" },
        });
        try {
            expect(
                (await viewer.get(url + "/sanctum/csrf-cookie")).status(),
            ).toBe(204);
            const token = (await viewer.storageState()).cookies.find(
                (c) => c.name === "XSRF-TOKEN",
            );
            expect(
                (
                    await viewer.post(url + "/login", {
                        headers: {
                            "X-XSRF-TOKEN": decodeURIComponent(token!.value),
                        },
                        data: { email: viewerEmail, password: viewerPassword },
                    })
                ).status(),
            ).toBe(204);
            expect(
                (
                    await viewer.get(
                        url + "/api/v1/invoices/" + doc.id + "/pdf",
                    )
                ).status(),
            ).toBe(403);
            const current = (await viewer.storageState()).cookies.find(
                (c) => c.name === "XSRF-TOKEN",
            );
            const logoutHeaders = {
                "X-XSRF-TOKEN": decodeURIComponent(current!.value),
            };
            expect(
                (
                    await viewer.patch(url + "/api/v1/settings", {
                        headers: logoutHeaders,
                        data: { document_language: "en" },
                    })
                ).status(),
            ).toBe(403);
            expect(
                (
                    await viewer.post(url + "/logout", {
                        headers: logoutHeaders,
                    })
                ).status(),
            ).toBe(204);
            expect((await viewer.get(url + "/api/v1/me")).status()).toBe(401);
        } finally {
            await viewer.dispose();
        }
        console.log(
            "HTTPS staging API: secure cookies, CSRF, reviewer gate, exact ledger, Urdu invoice/receipt PDFs, XLSX, SPA deep link, viewer denial and logout verified.",
        );
    } finally {
        await ctx.dispose();
    }
});
