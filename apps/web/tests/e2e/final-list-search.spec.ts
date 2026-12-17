import { test, expect } from "@playwright/test";
import { USERS, mockApi } from "./sprint2-helpers";

const record = (id: number, title: string) => ({
  case_id: id, backlog_id: id, issue_id: id, title, judul: title, judul_issue: title,
  kategori: "Bug", modul: "Portal", fitur: "Search", severity: "High", priority_score: 8.22,
  status_validasi: "Pending", status: "Ready for Development", assigned_to: null,
  created_at: "2026-12-16T00:00:00Z", updated_at: "2026-12-16T00:00:00Z",
  ringkasan_masalah: title, recommendation: null, last_push: null, pull_request: null,
});
for (const item of [
  { route: "/maintenance-case", api: "/maintenance-cases", label: "Cari Maintenance Case", role: USERS.maintenance },
  { route: "/maintenance-backlog", api: "/maintenance-backlog", label: "Cari Maintenance Backlog", role: USERS.maintenance },
  { route: "/maintenance-issue", api: "/developer/maintenance-issues", label: "Cari Maintenance Issue", role: USERS.developer },
  { route: "/riwayat", api: "/maintenance-backlog", label: "Cari backlog", role: USERS.maintenance },
]) {
  test(`${item.route} searches beyond the visible first page`, async ({ page }) => {
    const queries: string[] = [];
    await mockApi(page, item.role, ({ method, path, query }) => {
      if (method !== "GET" || path !== item.api) return;
      const search = query.get("search") ?? "";
      queries.push(search);
      return { body: { data: [search ? record(102, "Unique later record") : record(101, "First page fixture")],
        meta: { current_page: 1, last_page: search ? 1 : 2, per_page: 1, total: search ? 1 : 2,
          categories: ["Bug"], modules: ["Portal"] } } };
    });
    await page.goto(item.route);
    await expect(page.getByRole("row").filter({ hasText: "First page fixture" })).toBeVisible();
    await page.getByLabel(item.label, { exact: true }).fill("Unique later");
    await expect(page.getByRole("row").filter({ hasText: "Unique later record" })).toBeVisible();
    await expect(page.getByRole("row").filter({ hasText: "First page fixture" })).toHaveCount(0);
    expect(queries).toContain("Unique later");
  });
}
