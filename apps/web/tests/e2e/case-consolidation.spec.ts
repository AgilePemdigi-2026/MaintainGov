import { test, expect, type Page } from "@playwright/test";

test.skip(process.env.MG_CASE_FIXTURE !== "1", "Requires dedicated isolated Step 28C fixture database");

async function login(page: Page) {
  await page.goto("/login");
  await page.getByLabel("Email dinas", { exact: true }).fill("maintenance@maintaingov.test");
  await page.getByLabel("Kata sandi", { exact: true }).fill(process.env.MAINTAINGOV_DEMO_PASSWORD!);
  await page.getByRole("button", { name: "Masuk", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Analisis Feedback", exact: true })).toBeVisible();
}

test("confirmed consolidation preserves evidence and blocks redundant validation", async ({ page }) => {
  await login(page);
  await page.goto("/maintenance-case/2");
  await expect(page.getByRole("heading", {name:"Fixture login", exact:true})).toBeVisible();
  await expect(page.getByText("Synthetic browser fixture", {exact:true})).toBeVisible();
  await page.getByRole("button", { name: "Cari kandidat kasus" }).click();
  await page.getByRole("button", { name: /Tinjau konsolidasi/ }).click();
  const confirm = page.getByRole("button", { name: "Konfirmasi konsolidasi", exact: true });
  await expect(confirm).toBeDisabled();
  await expect(page.getByRole("button", { name: "Ya", exact: true })).toBeDisabled();
  await page.getByRole("checkbox", { name: /Saya telah meninjau/ }).check();
  // Simulate one stale response without altering real DB; next confirmation uses live API.
  await page.route("**/api/v1/maintenance-cases/2/consolidate", route => route.fulfill({status:409,contentType:"application/json",body:'{"message":"Evidence berubah"}'}), {times:1});
  await confirm.click();
  await expect(page.getByText(/Evidence atau status kasus berubah/)).toBeVisible();
  await expect(confirm).toHaveCount(0);
  await page.getByRole("button", { name: "Cari kandidat kasus" }).click();
  await page.getByRole("button", { name: /Tinjau konsolidasi/ }).click();
  await page.getByRole("checkbox", { name: /Saya telah meninjau/ }).check();
  await confirm.click();
  await expect(page.getByText("Kasus telah dikonsolidasi", {exact:true})).toBeVisible();
  await expect(page.getByRole("button", {name:"Ya",exact:true})).toHaveCount(0);
  await page.reload();
  await expect(page.getByText("Kasus telah dikonsolidasi", {exact:true})).toBeVisible();
  await page.goto("/maintenance-case/1");
  await expect(page.getByText("4 observasi · 3 evidence efektif", {exact:true})).toBeVisible();
  await page.getByRole("button", {name:"Ya",exact:true}).click();
  // Wait for the real validation response, not disappearance of the Ya button.
  const [validation] = await Promise.all([
    page.waitForResponse(r => new URL(r.url()).pathname === "/api/v1/maintenance-cases/1/validate" && r.request().method() === "POST"),
    page.getByRole("button", {name:"Konfirmasi",exact:true}).click(),
  ]);
  expect(validation.status()).toBe(200);
  const payload = await validation.json();
  expect(payload.success).toBe(true);
  expect(payload.data.case_id).toBe(1);
  expect(payload.data.status_validasi).toBe("Valid");
  expect(Number(payload.data.backlog_id)).toBeGreaterThan(0);
  await expect(page.getByText(/Diputuskan/)).toContainText("Valid");
  await page.reload();
  await expect(page.getByText(/Diputuskan/)).toContainText("Valid");
  await expect(page.getByRole("button", {name:"Ya",exact:true})).toHaveCount(0);
});

test("recurrence confirmation preserves resolved history and uses separate validation", async ({page}) => {
  await login(page);
  await page.goto("/maintenance-case/4");
  await expect(page.getByText("Synthetic browser fixture", {exact:true})).toBeVisible();
  await page.getByRole("button", {name:"Cari kandidat kasus"}).click();
  await expect(page.getByText(/Potensi masalah berulang; perlu verifikasi waktu dan konteks/)).toBeVisible();
  await expect(page.getByRole("button", {name:/Tinjau konsolidasi/})).toHaveCount(0);
  await page.getByRole("button", {name:/Tinjau recurrence/}).click();
  const confirm = page.getByRole("button", {name:"Konfirmasi recurrence",exact:true});
  await expect(confirm).toBeDisabled();
  await page.getByRole("checkbox", {name:/Saya telah meninjau waktu/}).check();
  await confirm.click();
  await expect(page.getByText("Recurrence tercatat", {exact:true})).toBeVisible();
  await page.reload();
  await expect(page.getByText("Recurrence tercatat", {exact:true})).toBeVisible();
  await expect(page.getByText(/1 identitas evidence digunakan untuk skor P3/)).toBeVisible();
  await page.getByRole("button", {name:"Ya",exact:true}).click();
  // Wait for the real validation response, not disappearance of the Ya button.
  const [validation] = await Promise.all([
    page.waitForResponse(r => new URL(r.url()).pathname === "/api/v1/maintenance-cases/4/validate" && r.request().method() === "POST"),
    page.getByRole("button", {name:"Konfirmasi",exact:true}).click(),
  ]);
  expect(validation.status()).toBe(200);
  const payload = await validation.json();
  expect(payload.success).toBe(true);
  expect(payload.data.case_id).toBe(4);
  expect(payload.data.status_validasi).toBe("Valid");
  expect(Number(payload.data.backlog_id)).toBeGreaterThan(0);
  await expect(page.getByText(/Diputuskan/)).toContainText("Valid");
  await page.reload();
  await expect(page.getByText(/Diputuskan/)).toContainText("Valid");
  await expect(page.getByRole("button", {name:"Ya",exact:true})).toHaveCount(0);
});

test("resolved historical replay is not recurrence", async ({page}) => {
  await login(page);
  await page.goto("/maintenance-case/5");
  await expect(page.getByText("Synthetic browser fixture", {exact:true})).toBeVisible();
  await page.getByRole("button", {name:"Cari kandidat kasus"}).click();
  await expect(page.getByText(/Riwayat selesai tanpa identitas tambahan/)).toBeVisible();
  await expect(page.getByRole("button", {name:/Tinjau recurrence/})).toHaveCount(0);
  await expect(page.getByText("Evidence historis sudah tercatat", {exact:true})).toBeVisible();
  await expect(page.getByRole("button", {name:"Ya",exact:true})).toBeDisabled();
});
