// UC04/UC05 (Sprint 2): uji UI terhadap kontrak v0.1 lewat mock API. Bukan bukti integrasi live.
import { test, expect } from "@playwright/test";
import { USERS, mockApi, paged } from "./sprint2-helpers";

const dev = { user_id: USERS.developer.user_id, nama: USERS.developer.nama };
const other = { user_id: 99, nama: "Sari Lestari" };
const PR_URL = "https://github.com/maintaingov/app/pull/42";

function issue(overrides: Record<string, unknown> = {}) {
  return {
    backlog_id: 7,
    case_id: 192,
    judul: "Login gagal setelah update",
    kategori: "Bug",
    modul: "Autentikasi",
    fitur: "Login",
    severity: "High",
    priority_score: 8.2,
    ringkasan_masalah: "Pengguna tidak dapat masuk setelah pembaruan.",
    recommendation: null,
    status: "Ready for Development",
    assigned_to: null,
    assigned_at: null,
    source_branch: null,
    last_push: null,
    pull_request: null,
    created_at: "2026-10-26T08:00:00Z",
    updated_at: "2026-10-26T08:00:00Z",
    ...overrides,
  };
}

const readyForPr = () => issue({
  status: "Ready for Pull Request",
  assigned_to: dev,
  assigned_at: "2026-10-27T08:00:00Z",
  source_branch: "feature/login-fix",
  last_push: { sha: "abcdef1234567", branch: "feature/login-fix", pushed_at: "2026-10-28T09:00:00Z" },
});

const branches = {
  issue_id: 7,
  source_branch: "feature/login-fix",
  suggested_target_branch: "develop",
  default_branch: "develop",
  branches: [{ name: "main" }, { name: "develop" }],
  repository: { full_name: "maintaingov/app" },
};

test("list shows Ready for Development issues", async ({ page }) => {
  const mock = await mockApi(page, USERS.developer, ({ method, path, query }) => {
    if (method === "GET" && path === "/developer/maintenance-issues") {
      expect(query.get("status")).toBe("Ready for Development");
      return { body: paged([issue()]) };
    }
  });
  await page.goto("/maintenance-issue");
  await expect(page.getByRole("heading", { name: "Maintenance Issue", exact: true })).toBeVisible();
  await expect(page.getByRole("link", { name: "Login gagal setelah update" })).toBeVisible();
  await expect(page.getByText("BKLG-0007")).toBeVisible();
  expect(mock.calls.some(call => call.path === "/developer/maintenance-issues")).toBe(true);
});

test("claim success updates status and assignee, POST sent once on double click", async ({ page }) => {
  let current = issue();
  const mock = await mockApi(page, USERS.developer, async ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: current } };
    if (method === "POST" && path === "/maintenance-backlogs/7/claim") {
      await new Promise(resolve => setTimeout(resolve, 300));
      current = issue({ status: "Sedang Dikerjakan", assigned_to: dev, assigned_at: "2026-10-27T08:00:00Z" });
      return { body: { data: current } };
    }
  });
  await page.goto("/maintenance-issue/7");
  await expect(page.getByRole("heading", { name: "Login gagal setelah update" })).toBeVisible();
  await expect(page.getByRole("button", { name: "Ajukan pull request" })).toBeDisabled();
  await page.getByRole("button", { name: "Kerjakan issue" }).dblclick();
  await expect(page.getByText("Sedang dikerjakan").first()).toBeVisible();
  await expect(page.getByText(USERS.developer.nama).first()).toBeVisible();
  await expect(page.getByRole("button", { name: "Kerjakan issue" })).toBeDisabled();
  expect(mock.calls.filter(call => call.method === "POST" && call.path === "/maintenance-backlogs/7/claim")).toHaveLength(1);
});

test("claim reports failed branch preparation without a manual retry button", async ({ page }) => {
  const branch = "maintenance/issue-7";
  let current = issue();
  const mock = await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: current } };
    if (method === "POST" && path === "/maintenance-backlogs/7/claim") {
      current = issue({
        status: "Sedang Dikerjakan", assigned_to: dev, assigned_at: "2026-10-27T08:00:00Z", source_branch: branch,
        branch_preparation: {
          status: "failed", branch, commit_sha: null,
          message: "GitHub sedang tidak dapat dihubungi.", error_code: "GITHUB_UNAVAILABLE",
        },
      });
      return { body: { data: current } };
    }
  });
  await page.goto("/maintenance-issue/7");
  await page.getByRole("button", { name: "Kerjakan issue" }).click();
  await expect(page.getByText("GitHub sedang tidak dapat dihubungi.")).toBeVisible();
  await expect(page.getByText("Klaim issue tetap tersimpan", { exact: false })).toBeVisible();
  await expect(page.getByText("Buat branch tersebut secara manual", { exact: false })).toBeVisible();
  await expect(page.getByRole("button", { name: "Siapkan branch GitHub" })).toHaveCount(0);
  expect(mock.calls.filter(call => call.method === "POST" && call.path === "/maintenance-backlogs/7/branch")).toHaveLength(0);
});

test("claim 409 shows taken message and locks the button", async ({ page }) => {
  let taken = false;
  await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") {
      return { body: { data: taken ? issue({ status: "Sedang Dikerjakan", assigned_to: other, assigned_at: "2026-10-27T08:00:00Z" }) : issue() } };
    }
    if (method === "POST" && path === "/maintenance-backlogs/7/claim") {
      taken = true;
      return { status: 409, body: { message: "Issue telah diambil Developer lain" } };
    }
  });
  await page.goto("/maintenance-issue/7");
  await page.getByRole("button", { name: "Kerjakan issue" }).click();
  await expect(page.getByText("Issue telah diambil Developer lain")).toBeVisible();
  // Nama pengambil sengaja tidak ditampilkan (tampilan assignee dihapus).
  await expect(page.getByText(other.nama)).toHaveCount(0);
  await expect(page.getByRole("button", { name: "Kerjakan issue" })).toBeDisabled();
});

test("Tim Maintenance sees access denied", async ({ page }) => {
  await mockApi(page, USERS.maintenance);
  await page.goto("/maintenance-issue");
  await expect(page.getByText("Akses ditolak")).toBeVisible();
});

test("PR form: empty submit shows incomplete message and sends no POST", async ({ page }) => {
  const mock = await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: readyForPr() } };
    if (method === "GET" && path === "/maintenance-backlogs/7/branches") return { body: { data: branches } };
  });
  await page.goto("/maintenance-issue/7/pull-request");
  await expect(page.getByRole("heading", { name: "Buat Pull Request" })).toBeVisible();
  await page.getByRole("button", { name: "Buat pull request" }).click();
  await expect(page.getByText("Lengkapi informasi Pull Request")).toBeVisible();
  await expect(page.getByLabel(/Judul pull request/)).toHaveAttribute("aria-invalid", "true");
  expect(mock.calls.filter(call => call.method === "POST")).toHaveLength(0);
});

test("PR form: success shows result with GitHub link and exact body", async ({ page }) => {
  const mock = await mockApi(page, USERS.developer, ({ method, path, body }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: readyForPr() } };
    if (method === "GET" && path === "/maintenance-backlogs/7/branches") return { body: { data: branches } };
    if (method === "POST" && path === "/maintenance-backlogs/7/pull-requests") {
      return {
        status: 201,
        body: {
          data: {
            pull_request_id: 1, github_pr_number: 42, github_pr_url: PR_URL, title: body.title,
            source_branch: "feature/login-fix", target_branch: body.target_branch,
            lifecycle_state: "open", created_at: "2026-10-29T09:00:00Z",
          },
        },
      };
    }
  });
  await page.goto("/maintenance-issue/7/pull-request");
  await page.getByLabel(/Judul pull request/).fill("fix(auth): perbaiki login");
  await page.getByLabel(/Deskripsi perubahan/).fill("Perbaikan login.");
  await page.getByRole("button", { name: "Buat pull request" }).click();
  await expect(page.getByText("Pull request berhasil dibuat")).toBeVisible();
  await expect(page.getByText("Open", { exact: true })).toBeVisible();
  await expect(page.getByText("#42")).toBeVisible();
  await expect(page.getByRole("link", { name: PR_URL })).toHaveAttribute("href", PR_URL);
  const post = mock.calls.filter(call => call.method === "POST");
  expect(post).toHaveLength(1);
  expect(post[0].body).toEqual({
    source_branch: "feature/login-fix",
    target_branch: "develop",
    title: "fix(auth): perbaiki login",
    description: "Perbaikan login.",
  });
});

test("PR form: GitHub 503 shows connection message and no success", async ({ page }) => {
  await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: readyForPr() } };
    if (method === "GET" && path === "/maintenance-backlogs/7/branches") return { body: { data: branches } };
    if (method === "POST" && path === "/maintenance-backlogs/7/pull-requests") {
      return { status: 503, body: { message: "Koneksi GitHub tidak tersedia" } };
    }
  });
  await page.goto("/maintenance-issue/7/pull-request");
  await page.getByLabel(/Judul pull request/).fill("fix(auth): perbaiki login");
  await page.getByLabel(/Deskripsi perubahan/).fill("Perbaikan login.");
  await page.getByRole("button", { name: "Buat pull request" }).click();
  await expect(page.getByText("Koneksi GitHub tidak tersedia")).toBeVisible();
  await expect(page.getByText("Pull request berhasil dibuat")).toHaveCount(0);
  await expect(page.getByLabel(/Judul pull request/)).toHaveValue("fix(auth): perbaiki login");
});

test("PR form: GitHub 401 shows token error and does not log out", async ({ page }) => {
  await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: readyForPr() } };
  });
  // More specific route registered last, so it wins over the helper's default 200.
  await page.route("**/api/v1/github/connection", route => route.fulfill({
    status: 401,
    contentType: "application/json",
    body: JSON.stringify({
      success: false,
      message: "GitHub authentication failed.",
      error: { code: "GITHUB_UNAUTHORIZED", message: "GitHub authentication failed." },
      data: { status: "unauthorized" },
    }),
  }));

  await page.goto("/maintenance-issue/7/pull-request");

  await expect(page.getByText("Token GitHub tidak valid atau sudah kedaluwarsa", { exact: false })).toBeVisible();
  await expect(page).toHaveURL(/\/maintenance-issue\/7\/pull-request$/);
  await expect(page.getByRole("button", { name: "Coba lagi" })).toBeVisible();
});

test("verify push: GitHub 401 shows token error and keeps the session", async ({ page }) => {
  const working = issue({
    status: "Sedang Dikerjakan",
    assigned_to: dev,
    assigned_at: "2026-10-27T08:00:00Z",
    source_branch: "feature/login-fix",
  });
  await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: working } };
    if (method === "POST" && path === "/maintenance-backlogs/7/push-verifications") {
      return {
        status: 401,
        body: {
          success: false,
          message: "GitHub authentication failed.",
          error: { code: "GITHUB_UNAUTHORIZED", message: "GitHub authentication failed." },
          data: null,
        },
      };
    }
  });

  await page.goto("/maintenance-issue/7");
  await page.getByRole("button", { name: "Verifikasi push GitHub" }).click();

  await expect(page.getByText("Token GitHub tidak valid atau sudah kedaluwarsa", { exact: false })).toBeVisible();
  await expect(page).toHaveURL(/\/maintenance-issue\/7$/);
});

test("mobile 375x812 shows the issue list heading", async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await mockApi(page, USERS.developer, ({ method, path }) => {
    if (method === "GET" && path === "/developer/maintenance-issues") return { body: paged([issue()]) };
  });
  await page.goto("/maintenance-issue");
  await expect(page.getByRole("heading", { name: "Maintenance Issue", exact: true })).toBeVisible();
});

// Effective priority is stored at two decimals. Do not collapse near-maximum
// values into an apparent 10/10 or hide terminal lifecycle filters.
test("effective score precision and terminal status filters are preserved", async ({ page }) => {
  const queries: string[] = [];
  await mockApi(page, USERS.developer, ({ method, path, query }) => {
    if (method === "GET" && path === "/developer/maintenance-issues") {
      const status = query.get("status") ?? "";
      queries.push(status);
      if (status === "Ready for Merge") return { body: paged([issue({ backlog_id: 8, case_id: 193, judul: "Awaiting merge fixture", status, priority_score: 9.96 })]) };
      if (status === "Selesai") return { body: paged([issue({ backlog_id: 9, case_id: 194, judul: "Completed fixture", status, priority_score: 9.99 })]) };
      return { body: paged([
        issue({ severity: "Medium", priority_score: 9.99 }),
        issue({ backlog_id: 8, case_id: 193, judul: "Other issue fixture", priority_score: 9.96 }),
      ]) };
    }
    if (method === "GET" && path === "/developer/maintenance-issues/7") return { body: { data: issue({ severity: "Medium", priority_score: 9.99 }) } };
  });
  await page.goto("/maintenance-issue");
  const top = page.getByRole("row").filter({ hasText: "Login gagal setelah update" });
  await expect(top.getByText("9.99/10", { exact: true })).toBeVisible();
  await expect(page.getByRole("row").filter({ hasText: "Other issue fixture" }).getByText("9.96/10", { exact: true })).toBeVisible();
  await page.getByLabel("Status", { exact: true }).selectOption("Ready for Merge");
  await expect(page.getByRole("link", { name: "Awaiting merge fixture" })).toBeVisible();
  await expect(page.getByText("Ready for merge", { exact: true })).toBeVisible();
  await page.getByLabel("Status", { exact: true }).selectOption("Selesai");
  await expect(page.getByRole("link", { name: "Completed fixture" })).toBeVisible();
  expect(queries).toContain("Ready for Merge");
  expect(queries).toContain("Selesai");
  await page.goto("/maintenance-issue/7");
  await expect(page.getByText("High (9.99)", { exact: true })).toBeVisible();
});
