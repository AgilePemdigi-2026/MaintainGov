// Kontrak frontend Sprint 2 (UC02–UC06), draf v0.1 mengikuti docs/ARCHITECTURE.md §4–6.
// Nama field mengikuti PDM (maintenance_case, maintenance_backlog, pull_request). Sesuaikan
// bila kontrak final Axel (UC02/UC03) dan Hanif (UC04/UC05) di contracts/ berbeda.
import type { AuthUser, CaseStatus } from "@/lib/types";

export type { AuthUser, CaseStatus };

export type Severity = "Critical" | "High" | "Medium" | "Low";

/** "Maintenance Issue" adalah backlog dalam konteks pengerjaan (glossary SRS), bukan tabel baru. */
export type BacklogStatus =
  | "Ready for Development"
  | "Sedang Dikerjakan"
  | "Ready for Pull Request"
  | "Ready for Merge"
  | "Selesai";

export interface Paged<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number; categories?: string[]; modules?: string[] };
}

export interface CaseReview {
  review_id: number;
  source_review_id: string;
  teks_ulasan: string;
  rating: number;
  sumber?: string | null;
  tanggal_ulasan?: string | null;
}

export interface MaintenanceCase {
  case_id: number;
  judul_issue: string;
  kategori: string;
  modul: string;
  fitur: string;
  severity: Severity | string;
  /** Skor 0–10 dari UC01 (services/analysis). */
  priority_score: number;
  ringkasan_masalah: string;
  recommendation: string | null;
  status_validasi: CaseStatus;
  validated_at: string | null;
  validator?: Pick<AuthUser, "user_id" | "nama"> | null;
  created_at: string | null;
  review_count?: number;
  backlog_id?: number | null;
}

export interface MaintenanceCaseDetail extends MaintenanceCase {
  reviews: CaseReview[];
}

export interface CaseListQuery {
  page?: number;
  status?: CaseStatus | "";
  search?: string;
  kategori?: string;
  severity?: string;
}

export type CaseDecision = "Valid" | "Tidak Valid";

/** Respons POST /maintenance-cases/{id}/validate (MaintenanceCaseController, PR #31). */
export interface CaseValidationResult {
  case_id: number;
  status_validasi: CaseStatus;
  validator_id: number;
  validated_at: string;
  keputusan: "Ya" | "Tidak";
  backlog_id: number | null;
}

export interface PullRequestInfo {
  pr_id: number;
  github_pr_number: number;
  url: string;
  judul: string;
  source_branch: string;
  target_branch: string;
  /** Status GitHub lifecycle; UC05 hanya membuat PR berstatus Open. */
  status: "Open" | "Closed" | "Merged";
  created_at: string;
  /** UC06 (additive): label review SRS dan kesiapan merge; null bila backend lama. */
  review_status?: string | null;
  review_state?: string | null;
  ready_for_merge?: boolean;
}

export interface MaintenanceBacklog {
  backlog_id: number;
  case_id: number;
  judul: string;
  kategori: string;
  modul: string;
  fitur: string;
  severity: Severity | string;
  priority_score: number;
  ringkasan_masalah: string;
  recommendation: string | null;
  status: BacklogStatus;
  assigned_to: Pick<AuthUser, "user_id" | "nama"> | null;
  assigned_at: string | null;
  source_branch: string | null;
  /** Diisi backend setelah push GitHub terverifikasi (UC04); null bila belum. */
  last_push: { sha: string; branch: string; pushed_at: string } | null;
  pull_request: PullRequestInfo | null;
  /** Hanya ada pada respons klaim atau setelah penyiapan branch dicoba. */
  branch_preparation?: BranchPreparation | null;
  created_at: string | null;
  updated_at: string | null;
}

/** Hasil idempotent penyiapan branch kerja di GitHub (UC04). */
export interface BranchPreparation {
  status: "created" | "exists" | "failed";
  branch: string;
  commit_sha: string | null;
  message: string;
  error_code: string | null;
}

export interface BacklogListQuery {
  page?: number;
  status?: BacklogStatus | "";
  search?: string;
  modul?: string;
  severity?: string;
}

/** Field yang boleh diubah Tim Maintenance pada UC03 selama status Ready for Development. */
export interface BacklogUpdate {
  judul: string;
  modul: string;
  fitur: string;
  severity: Severity | string;
  priority_score: number;
  ringkasan_masalah: string;
  recommendation: string | null;
}

export interface PullRequestOptions {
  source_branch: string;
  target_branches: string[];
  default_target: string | null;
  repository: string;
}

export interface PullRequestCreate {
  target_branch: string;
  judul: string;
  deskripsi: string;
}

/** UC06 — status lifecycle Pull Request yang disinkronkan dari GitHub. */
export type PullRequestLifecycle = "open" | "closed" | "merged";

/** Ringkasan keputusan review gabungan seluruh reviewer. */
export type PullRequestReviewState = "pending" | "approved" | "changes_requested";

export type PullRequestReviewDecision = "APPROVE" | "REQUEST_CHANGES";

export interface PullRequestReviewerRef {
  user_id: number | null;
  nama: string | null;
  github_login: string | null;
}

export interface PullRequestReview {
  code_review_id: number;
  github_review_id: number | null;
  reviewer_id: number | null;
  reviewer: PullRequestReviewerRef;
  reviewer_login: string;
  /** State asli GitHub: APPROVED, CHANGES_REQUESTED, COMMENTED, DISMISSED, PENDING. */
  github_state: string;
  decision: "approved" | "changes_requested" | "dismissed" | "commented";
  body: string | null;
  commit_id: string | null;
  html_url: string | null;
  source: string;
  submitted_at: string | null;
  synced_at: string | null;
}

export interface PullRequestIssueRef {
  issue_id: number;
  backlog_id: number;
  title: string | null;
  status: BacklogStatus;
  source_branch: string | null;
}

/** Snapshot Pull Request yang dipakai halaman daftar dan detail UC06. */
export interface PullRequestRecord {
  pull_request_id: number;
  issue_id: number;
  backlog_id: number;
  developer_id: number;
  developer: PullRequestReviewerRef | null;
  author: PullRequestReviewerRef;
  repository: { full_name: string; owner: string | null; name: string | null; html_url: string | null };
  source_branch: string;
  target_branch: string;
  title: string;
  description: string | null;
  github_pr_number: number;
  github_pr_url: string;
  lifecycle_state: PullRequestLifecycle;
  is_draft: boolean;
  review_state: PullRequestReviewState;
  merged_at: string | null;
  closed_at: string | null;
  github_created_at: string | null;
  github_updated_at: string | null;
  last_synced_at: string | null;
  head_sha: string | null;
  base_sha: string | null;
  created_at: string | null;
  issue: PullRequestIssueRef | null;
}

export interface PullRequestSummary extends PullRequestRecord {
  reviews_count: number;
}

export interface PullRequestDetail extends PullRequestRecord {
  reviews: PullRequestReview[];
  review_summary: { approved: number; changes_requested: number; dismissed: number };
}

export interface PullRequestListQuery {
  status?: PullRequestLifecycle | "all" | "";
  search?: string;
  page?: number;
  per_page?: number;
}

export interface PullRequestReviewSubmission {
  decision: PullRequestReviewDecision;
  notes?: string;
  idempotency_key?: string;
}

export interface PullRequestReviewResult {
  pull_request: PullRequestDetail;
  review: PullRequestReview;
  created: boolean;
  reconciled: boolean;
  idempotent_replay: boolean;
  sync_pending: boolean;
  message: string;
}
