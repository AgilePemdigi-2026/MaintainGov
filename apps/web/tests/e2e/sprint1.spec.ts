import { test, expect, type BrowserContext, type Page } from "@playwright/test";

const password = process.env.MAINTAINGOV_DEMO_PASSWORD || "password123";
const alerts = (page: Page) => page.locator('p[role="alert"]');

async function submitLogin(page: Page, expectedStatus: number) {
  const [response] = await Promise.all([
    page.waitForResponse(response => response.request().method() === "POST" && new URL(response.url()).pathname.endsWith("/auth/login")),
    page.getByRole("button", { name: "Masuk", exact: true }).click(),
  ]);
  expect(response.status(), `Login returned HTTP ${response.status()}; expected ${expectedStatus}. Check credentials, CSRF and the shared login rate limit.`).toBe(expectedStatus);
}

async function login(page: Page, role = "maintenance") {
  await page.goto("/login");
  await page.getByLabel("Email dinas", { exact: true }).fill(role + "@maintaingov.test");
  await page.getByLabel("Kata sandi", { exact: true }).fill(password);
  await submitLogin(page, 200);
  await expect(page.getByRole("heading", { name: role === "maintenance" ? "Analisis Feedback" : "Maintenance Backlog", exact: true })).toBeVisible();
}

const applicationTest = test.extend<{}, { maintenanceSession: Awaited<ReturnType<BrowserContext["storageState"]>> }>({
  maintenanceSession: [async ({ browser }, use, workerInfo) => {
    const page = await browser.newPage({ baseURL: workerInfo.project.use.baseURL });
    try {
      await login(page);
      await use(await page.context().storageState());
    } finally {
      await page.close();
    }
  }, { scope: "worker" }],
  storageState: async ({ maintenanceSession }, use) => {
    await use(maintenanceSession);
  },
});

function csv(rows = 3) {
  return "reviewId,Review Teks,rating,date\n" + Array.from({ length: rows }, (_, i) =>
    `browser-${i + 1},Tidak bisa login setelah update,1,2026-10-26 08:00:00`).join("\n");
}

async function selectCsv(page: Page, rows = 3) {
  await page.getByLabel("Dataset feedback CSV").setInputFiles({ name: "browser.csv", mimeType: "text/csv", buffer: Buffer.from(csv(rows)) });
}

async function upload(page: Page, rows = 3) {
  await selectCsv(page, rows);
  await page.getByRole("button", { name: "Analisis feedback", exact: true }).click();
  await expect(page.getByRole("heading", { name: /Batch #.*Selesai/ })).toBeVisible();
  await expect(page.getByRole("heading", { name: "Hasil per ulasan" })).toBeVisible();
}

test("login validates fields, rejects invalid credentials, supports both roles and logout", async ({ page }) => {
  await page.goto("/login");
  await page.getByRole("button", { name: "Masuk", exact: true }).click();
  expect(await page.getByLabel("Email dinas", { exact: true }).evaluate((el: HTMLInputElement) => el.validity.valueMissing)).toBe(true);
  await page.getByLabel("Email dinas", { exact: true }).fill("maintenance@maintaingov.test");
  await page.getByLabel("Kata sandi", { exact: true }).fill("wrong-password");
  await submitLogin(page, 401);
  await expect(alerts(page)).toBeVisible();
  await login(page);
  await page.getByRole("button", { name: "Keluar", exact: true }).click();
  await expect(page).toHaveURL(/\/login$/);
  await page.goto("/analisis-feedback");
  await expect(page).toHaveURL(/\/login$/);
  await login(page, "developer");
  await page.getByRole("button", { name: "Keluar", exact: true }).click();
  await expect(page).toHaveURL(/\/login$/);
});

test("CSV replacement, pagination beyond 200, source reviews, refresh and expired session", async ({ page }) => {
  await login(page);
  const input = page.getByLabel("Dataset feedback CSV");
  const submit = page.getByRole("button", { name: "Analisis feedback", exact: true });
  await input.setInputFiles({ name: "wrong.txt", mimeType: "text/plain", buffer: Buffer.from("x") });
  await expect(alerts(page)).toContainText("Pilih file CSV.");
  await expect(submit).toBeDisabled();
  await input.setInputFiles({ name: "big.csv", mimeType: "text/csv", buffer: Buffer.alloc(10_000_001) });
  await expect(alerts(page)).toContainText("10.000.000 byte");
  await expect(submit).toBeDisabled();
  await input.setInputFiles({ name: "invalid.csv", mimeType: "text/csv", buffer: Buffer.from("wrong,columns\nx,y\n") });
  await submit.click();
  await expect(alerts(page)).toBeVisible();
  await expect(submit).toBeDisabled();
  await expect(input).toHaveValue("");
  await upload(page, 201);
  const reviews = page.locator('section[aria-labelledby="review-heading"]');
  for (let i = 0; i < 8; i++) {
    await expect(reviews.getByText(`Halaman ${i + 1} dari 9 · 201 data`, { exact: true })).toBeVisible();
    await reviews.getByRole("button", { name: "Berikutnya", exact: true }).click();
  }
  await expect(reviews.getByRole("cell", { name: "browser-201", exact: true })).toBeVisible();
  await expect(reviews.getByRole("button", { name: "Berikutnya", exact: true })).toBeDisabled();
  const item = page.locator("article").first();
  await item.getByRole("button", { name: "Lihat ulasan pembentuk case", exact: true }).click();
  await expect(item.getByText("Halaman 1 dari 9 · 201 data", { exact: true })).toBeVisible();
  await item.getByRole("button", { name: "Berikutnya", exact: true }).click();
  await expect(item.getByText("Halaman 2 dari 9 · 201 data", { exact: true })).toBeVisible();
  const url = page.url();
  await page.reload();
  await expect(page.getByRole("heading", { name: /Batch #.*Selesai/ })).toBeVisible();
  expect(page.url()).toBe(url);
  await page.route("**/api/v1/analysis-batches/*/reviews?**", route => route.fulfill({ status: 401, contentType: "application/json", body: '{"message":"Unauthenticated."}' }));
  await page.locator('section[aria-labelledby="review-heading"]').getByRole("button", { name: "Berikutnya", exact: true }).click();
  await expect(page).toHaveURL(/\/login$/);
});

test("transient status error recovers automatically", async ({ page }) => {
  await login(page);
  let failed = false;
  await page.route("**/api/v1/analysis-batches/*/status", async route => {
    if (!failed) { failed = true; await route.fulfill({ status: 503, contentType: "application/json", body: '{"message":"Gangguan status sementara"}' }); }
    else await route.continue();
  });
  await upload(page);
  expect(failed).toBe(true);
  await expect(alerts(page)).toHaveCount(0);
});

test("manual status refresh resumes a paused poll", async ({ page }) => {
  await login(page);
  await page.route("**/api/v1/analysis-batches/*/status", route => route.fulfill({ status: 400, contentType: "application/json", body: '{"message":"Status perlu dimuat ulang"}' }));
  await selectCsv(page);
  await page.getByRole("button", { name: "Analisis feedback", exact: true }).click();
  await expect(alerts(page)).toContainText("Pembaruan otomatis dijeda.");
  await page.unroute("**/api/v1/analysis-batches/*/status");
  await page.getByRole("button", { name: "Cek status sekarang", exact: true }).click();
  await expect(page.getByRole("heading", { name: /Batch #.*Selesai/ })).toBeVisible();
});

test("mobile viewport can upload and read results", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await login(page);
  await upload(page);
  await expect(page.getByRole("status").filter({ hasText: "Feedback berhasil diproses" })).toBeVisible();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  expect(overflow).toBe(false);
});


applicationTest("application selector exposes verified identifiers", async ({ page }) => {
  await page.goto("/analisis-feedback");

  const selector = page.getByLabel(
    "Aplikasi sumber feedback",
    { exact: true }
  );

  await expect(selector).toBeVisible();

  await expect(selector.locator("option")).toHaveCount(5);

  const values = await selector.locator("option").evaluateAll(
    options => options.map(
      option => (option as HTMLOptionElement).value
    )
  );

  expect(values).toEqual([
    "",
    "tangerang-live",
    "id.go.jakarta.smartcity.jaki",
    "com.sapawarga.jds",
    "__custom"
  ]);

  await selector.selectOption("__custom");

  await expect(
    page.getByLabel("ID aplikasi lainnya")
  ).toBeVisible();

  await selector.selectOption("tangerang-live");

  await expect(
    page.getByLabel("ID aplikasi lainnya")
  ).toHaveCount(0);
});


applicationTest("application selection preserves upload idempotency", async ({ page }) => {
  await page.goto("/analisis-feedback");

  const captured: Array<{
    key: string;
    body: string;
  }> = [];

  await page.route(
    "**/api/v1/analysis-batches",
    async route => {
      if (route.request().method() !== "POST") {
        await route.continue();
        return;
      }

      captured.push({
        key: route.request().headers()["idempotency-key"] ?? "",
        body: route.request().postDataBuffer()?.toString("utf8") ?? ""
      });

      await route.fulfill({
        status: 503,
        contentType: "application/json",
        body: JSON.stringify({
          message: "Simulated temporary upload failure"
        })
      });
    }
  );

  const selector = page.getByLabel(
    "Aplikasi sumber feedback",
    { exact: true }
  );

  const submit = page.getByRole(
    "button",
    { name: "Analisis feedback", exact: true }
  );

  await selector.selectOption("__custom");

  await page.getByLabel(
    "ID aplikasi lainnya"
  ).fill("test-app-a");

  await selectCsv(page);

  async function attempt(expected: number) {
    await submit.click();

    await expect.poll(
      () => captured.length
    ).toBe(expected);

    await expect(submit).toBeEnabled();
  }

  await attempt(1);

  expect(captured[0].key).not.toBe("");

  expect(captured[0].body).toContain(
    'name="app_key"'
  );

  expect(captured[0].body).toContain(
    "test-app-a"
  );

  await attempt(2);

  expect(captured[1].key).toBe(
    captured[0].key
  );

  await page.getByLabel(
    "ID aplikasi lainnya"
  ).fill("test-app-b");

  await attempt(3);

  expect(captured[2].key).not.toBe(
    captured[1].key
  );

  expect(captured[2].body).toContain(
    "test-app-b"
  );

  await selector.selectOption("");

  await attempt(4);

  expect(captured[3].key).not.toBe(
    captured[2].key
  );

  expect(captured[3].body).not.toContain(
    'name="app_key"'
  );

  await selector.selectOption("__custom");
  await page.getByLabel("ID aplikasi lainnya").fill(" TEST-APP-A ");
  await attempt(5);
  expect(captured[4].key).toBe(captured[0].key);
  expect(captured[4].body).toContain("test-app-a");

  await selectCsv(page, 4);
  await attempt(6);
  expect(captured[5].key).not.toBe(captured[4].key);

  await page.getByLabel("Dataset feedback CSV").setInputFiles({
    name: "same-content-renamed.csv", mimeType: "text/csv", buffer: Buffer.from(csv()),
  });
  await attempt(7);
  expect(captured[6].key).toBe(captured[0].key);
});


applicationTest("application selector rejects invalid custom identity", async ({ page }) => {
  await page.goto("/analisis-feedback");

  let uploadRequests = 0;

  await page.route(
    "**/api/v1/analysis-batches",
    async route => {
      if (route.request().method() === "POST") {
        uploadRequests += 1;
      }

      await route.fulfill({
        status: 500,
        contentType: "application/json",
        body: '{"message":"Unexpected upload"}'
      });
    }
  );

  await page.getByLabel(
    "Aplikasi sumber feedback"
  ).selectOption("__custom");

  await page.getByLabel(
    "ID aplikasi lainnya"
  ).fill("invalid app!");

  await selectCsv(page);

  await page.getByRole(
    "button",
    { name: "Analisis feedback", exact: true }
  ).click();

  await expect(
    page.locator('p[role="alert"]')
  ).toContainText("ID aplikasi wajib diisi");

  expect(uploadRequests).toBe(0);
});

applicationTest("application upload recovers from a persisted response loss and holds submission until status arrives", async ({ page }) => {
  await page.goto("/analisis-feedback");
  const selector = page.getByLabel("Aplikasi sumber feedback", { exact: true });
  const submit = page.getByRole("button", { name: "Analisis feedback", exact: true });
  const captured: Array<{ key: string; status: number; batchId: number | undefined }> = [];

  let releaseStatus = () => {};
  const holdStatus = new Promise<void>(resolve => { releaseStatus = resolve; });
  let statusRequested = false;
  await page.route("**/api/v1/analysis-batches/*/status", async route => {
    statusRequested = true;
    await holdStatus;
    await route.continue();
  });
  await page.route("**/api/v1/analysis-batches", async route => {
    if (route.request().method() !== "POST") {
      await route.continue();
      return;
    }
    const response = await route.fetch();
    const body = await response.json() as { data?: { batch_id: number } };
    captured.push({
      key: route.request().headers()["idempotency-key"] ?? "",
      status: response.status(),
      batchId: body.data?.batch_id,
    });
    if (captured.length === 1) await route.abort("failed");
    else await route.fulfill({ response });
  });

  try {
    // The auto-selection fixture has no application metadata, so a new key would create a second batch.
    await selectCsv(page, 5);
    await submit.click();
    await expect(alerts(page)).toBeVisible();
    expect(captured[0]).toMatchObject({ status: 202, batchId: expect.any(Number) });
    expect(captured[0].key).not.toBe("");

    await selector.selectOption("tangerang-live");
    await selector.selectOption("");
    await submit.click();
    await expect.poll(() => statusRequested).toBe(true);
    expect(captured).toEqual([captured[0], captured[0]]);
    await expect(page).toHaveURL(new RegExp(`\\?batch=${captured[0].batchId}$`));
    await expect(submit).toBeDisabled();
  } finally {
    releaseStatus();
  }
  await expect(page.getByRole("heading", { name: /Batch #.*Selesai/ })).toBeVisible();
});

applicationTest("application upload preserves the CSV after an identity conflict", async ({ page }) => {
  await page.goto("/analisis-feedback");
  const selector = page.getByLabel("Aplikasi sumber feedback", { exact: true });
  const submit = page.getByRole("button", { name: "Analisis feedback", exact: true });
  const input = page.getByLabel("Dataset feedback CSV");
  await selector.selectOption("com.sapawarga.jds");
  await input.setInputFiles({
    name: "feedback-with-app.csv",
    mimeType: "text/csv",
    buffer: Buffer.from([
      "reviewId,Review Teks,rating,date,package_name",
      "browser-app-conflict,Tidak bisa login setelah update,1,2026-10-26 08:00:00,tangerang-live",
    ].join("\n")),
  });
  const rejection = page.waitForResponse(response => response.request().method() === "POST"
    && new URL(response.url()).pathname.endsWith("/analysis-batches"));
  await submit.click();
  const response = await rejection;
  expect(response.status()).toBe(422);
  expect(await response.json()).toMatchObject({ errors: { app_key: expect.any(Array) } });
  await expect(alerts(page)).toBeVisible();
  await expect(input).toHaveValue(/feedback-with-app\.csv$/);

  await selector.selectOption("tangerang-live");
  await submit.click();
  await expect(page.getByRole("heading", { name: /Batch #.*Selesai/ })).toBeVisible();
});

applicationTest("application upload locks restored batches until status is known", async ({ page }) => {
  let releaseStatus = () => {};
  const holdStatus = new Promise<void>(resolve => {
    releaseStatus = resolve;
  });

  let statusRequested = false;

  await page.route(
    "**/api/v1/analysis-batches/999999999/status",
    async route => {
      statusRequested = true;
      await holdStatus;

      await route.fulfill({
        status: 404,
        contentType: "application/json",
        body: JSON.stringify({
          message: "Batch not found"
        }),
      });
    }
  );

  await page.goto("/analisis-feedback?batch=999999999");

  const selector = page.getByLabel("Aplikasi sumber feedback");
  const input = page.getByLabel("Dataset feedback CSV");
  const submit = page.getByRole("button", {
    name: "Analisis feedback",
    exact: true,
  });

  try {
    await expect.poll(() => statusRequested).toBe(true);

    await expect(selector).toBeDisabled();
    await expect(input).toBeDisabled();
    await expect(submit).toBeDisabled();
  } finally {
    releaseStatus();
  }

  await expect(alerts(page)).toContainText(
    "Batch tidak ditemukan atau tidak dapat diakses."
  );

  await expect(page).not.toHaveURL(/batch=999999999/);
  await expect(selector).toBeEnabled();
  await expect(input).toBeEnabled();

  await selectCsv(page);
  await expect(submit).toBeEnabled();
});
