"use client";
// UC02 (Feature 4a): detail Maintenance Case dan keputusan validasi (Ya / Tidak).
import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ApiError } from "@/lib/api";
import { apiFetch, ApiError as MatchingApiError } from "@/lib/api-client";
import { RoleGate, useSession } from "@/components/workspace/session";
import {
  Alert, CaseStatusPill, EmptyState, ErrorState, InfoRow, PageHeader, PriorityBar, SeverityBadge, SkeletonRows,
} from "@/components/workspace/ui";
import { sprint2Api } from "@/lib/sprint2/client";
import { MESSAGES, backlogCode, caseCode, formatDateTime, priorityLabel } from "@/lib/sprint2/labels";
import type { CaseDecision, MaintenanceCaseDetail } from "@/lib/sprint2/types";

type Consolidation = {
  consolidated_into_case_id: number | null;
  linked_source_case_ids: number[];
  observations: number;
  unique_linked_identities: number;
  unlinked_observations: number;
  effective_evidence_count: number;
  historical_replay_of_case_id?: number | null;
  priority?: { priority_model: string | null; priority_frequency: number | null; priority_input_severity: string | null; analytical_priority_score: number | string | null; priority_score: number | string; priority_override_at?: string | null } | null;
  recurrence?: { target_case_id: number; reference_at: string; new_evidence_count: number; confirmed_at: string } | null;
};
type MatchCandidate = {
  target_case_id: number;
  target_title: string;
  proposal: string;
  lifecycle: string;
  shared_versions: number;
  shared_identities: number;
  pairwise_new_identities: number;
  union_identities: number;
  eligible_for_confirmation: boolean;
  eligible_for_recurrence?: boolean;
  recurrence_reference_at?: string | null;
  post_reference_evidence_count?: number;
  evidence_token: string;
};
type Envelope<T> = { success: boolean; data: T };
const MATCH_LABELS: Record<string, string> = {
  SHARED_VERSION_REVIEW: "Versi ulasan sama",
  EDITED_IDENTITY_REVIEW: "Identitas sama, versi berbeda",
  INCOMPATIBLE_METADATA_REVIEW: "Konteks masalah perlu ditinjau",
};
const LIFECYCLE_LABELS: Record<string, string> = {
  OPEN_CASE_REVIEW: "Kasus sebelumnya belum selesai",
  REJECTED_HISTORY_REVIEW_ONLY: "Riwayat kasus tidak valid",
  RESOLVED_HISTORY_REVIEW_NO_NEW_IDENTITY: "Riwayat selesai tanpa identitas tambahan terhadap kasus tersebut",
  POSSIBLE_RECURRENCE_REVIEW: "Potensi masalah berulang; perlu verifikasi waktu dan konteks",
};

const NOT_FOUND = "Maintenance Case tidak ditemukan";

function NotFound() {
  return (
    <div className="ws-content">
      <PageHeader crumbs={[{ label: "Tim Maintenance" }, { label: "Maintenance Case", href: "/maintenance-case" }]} title="Maintenance Case" />
      <div className="ws-card">
        <EmptyState
          title={NOT_FOUND}
          text="Kasus mungkin sudah dihapus atau tautan tidak valid."
          action={<Link className="ws-btn ws-btn--outline" href="/maintenance-case">Kembali ke daftar</Link>}
        />
      </div>
    </div>
  );
}

function CaseDetail({ id }: { id: number }) {
  const { handleError } = useSession();
  const [data, setData] = useState<MaintenanceCaseDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [confirming, setConfirming] = useState<CaseDecision | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [success, setSuccess] = useState<string | null>(null);
  const [actionError, setActionError] = useState<{ message: string; retry: CaseDecision | null } | null>(null);
  const submittingRef = useRef(false);
  const [consolidation, setConsolidation] = useState<Consolidation | null>(null);
  const [candidates, setCandidates] = useState<MatchCandidate[] | null>(null);
  const [matchLoading, setMatchLoading] = useState(false);
  const [matchError, setMatchError] = useState<string | null>(null);
  const [selectedMatch, setSelectedMatch] = useState<MatchCandidate | null>(null);
  const [reviewed, setReviewed] = useState(false);
  const [matchSaving, setMatchSaving] = useState(false);
  const matchingBusy = useRef(false);

  const load = useCallback(async (silent = false) => {
    if (!silent) setLoading(true);
    setLoadError(null);
    try {
      const [detail, summary] = await Promise.all([
        sprint2Api.getCase(id),
        apiFetch<Envelope<Consolidation>>(`/maintenance-cases/${id}/consolidation`),
      ]);
      if (!summary.data || !Array.isArray(summary.data.linked_source_case_ids)) {
        throw new Error("Status konsolidasi tidak tersedia.");
      }
      setConsolidation(summary.data);
      setData(detail);
      setNotFound(false);
    } catch (err) {
      setConsolidation(null);
      if ((err instanceof ApiError || err instanceof MatchingApiError) && err.status === 404) setNotFound(true);
      else setLoadError(handleError(err, "Maintenance Case tidak dapat dimuat."));
    } finally {
      setLoading(false);
    }
  }, [id, handleError]);

  useEffect(() => { void load(); }, [load]);

  const submit = async (decision: CaseDecision) => {
    if (submittingRef.current || matchingBusy.current || !consolidation || consolidation.consolidated_into_case_id !== null) return;
    if (decision === "Valid" && consolidation.historical_replay_of_case_id != null) return;
    submittingRef.current = true;
    setSubmitting(true);
    setActionError(null);
    setSuccess(null);
    try {
      const result = await sprint2Api.validateCase(id, decision);
      setData(prev => (prev ? {
        ...prev, status_validasi: result.status_validasi, validated_at: result.validated_at, backlog_id: result.backlog_id,
      } : prev));
      setSuccess(decision === "Valid" ? MESSAGES.caseValid : MESSAGES.caseInvalid);
      setConfirming(null);
    } catch (err) {
      const message = handleError(err, "Keputusan tidak dapat disimpan. Coba lagi.");
      setConfirming(null);
      if (err instanceof ApiError && err.status === 409) {
        setActionError({ message, retry: null });
        await load(true);
      } else {
        setActionError({ message, retry: err instanceof ApiError && err.status === 403 ? null : decision });
      }
    } finally {
      submittingRef.current = false;
      setSubmitting(false);
    }
  };

  const fetchMatches = async () => {
    if (matchingBusy.current || submittingRef.current) return;
    matchingBusy.current = true;
    setMatchLoading(true);
    setMatchError(null);
    setSelectedMatch(null);
    setReviewed(false);
    setConfirming(null);
    setCandidates(null);
    try {
      const result = await apiFetch<Envelope<MatchCandidate[]>>(`/maintenance-cases/${id}/match-candidates`);
      if (!Array.isArray(result.data)) throw new Error("Kandidat tidak tersedia.");
      setCandidates(result.data);
    } catch (err) {
      setMatchError(handleError(err, "Kandidat kasus tidak dapat dimuat."));
    } finally {
      matchingBusy.current = false;
      setMatchLoading(false);
    }
  };

  const confirmMatch = async () => {
    if (!selectedMatch || (!selectedMatch.eligible_for_confirmation && !selectedMatch.eligible_for_recurrence) || !reviewed || matchingBusy.current || submittingRef.current || !consolidation || consolidation.consolidated_into_case_id !== null) return;
    matchingBusy.current = true;
    setMatchSaving(true);
    setMatchError(null);
    setConfirming(null);
    setActionError(null);
    setSuccess(null);
    try {
      const recurrence = !!selectedMatch.eligible_for_recurrence;
      await apiFetch<Envelope<Consolidation>>(`/maintenance-cases/${id}/${recurrence ? "recurrence" : "consolidate"}`, {
        method: "POST", headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ target_case_id: selectedMatch.target_case_id, confirmed: true, evidence_token: selectedMatch.evidence_token }),
      });
      setSuccess(recurrence ? "Recurrence tercatat. Riwayat backlog lama tidak berubah." : "Konsolidasi berhasil. Riwayat ulasan tetap tersedia.");
      await load(true);
    } catch (err) {
      setMatchError(err instanceof MatchingApiError && err.status === 409
        ? "Evidence atau status kasus berubah. Tinjau ulang kandidat sebelum mengonfirmasi."
        : handleError(err, "Konsolidasi belum dapat dikonfirmasi. Periksa status kasus sebelum mencoba lagi."));
      await load(true);
    } finally {
      setCandidates(null);
      setSelectedMatch(null);
      setReviewed(false);
      matchingBusy.current = false;
      setMatchSaving(false);
    }
  };

  if (loading && !data) return <div className="ws-content"><SkeletonRows rows={6} /></div>;
  if (notFound) return <NotFound />;
  if (loadError || !data) {
    return <div className="ws-content"><ErrorState message={loadError ?? "Maintenance Case tidak dapat dimuat."} onRetry={() => void load()} /></div>;
  }

  const linkedTarget = consolidation?.consolidated_into_case_id ?? null;
  const historicalReplay = consolidation?.historical_replay_of_case_id ?? null;
  const policy = consolidation?.priority;
  const isPending = data.status_validasi === "Pending" && linkedTarget === null && consolidation !== null;
  const decisionBlocked = submitting || matchLoading || matchSaving || selectedMatch !== null;
  const backlogId = data.backlog_id ?? null;
  const reviews = data.reviews ?? [];

  return (
    <div className="ws-content">
      <PageHeader
        crumbs={[
          { label: "Tim Maintenance" },
          { label: "Maintenance Case", href: "/maintenance-case" },
          { label: caseCode(data.case_id) },
        ]}
        title={data.judul_issue}
        meta={
          <>
            <span>{caseCode(data.case_id)}</span>{" "}
            {linkedTarget !== null ? <strong>Terkonsolidasi</strong> : <CaseStatusPill status={data.status_validasi} />}{" "}
            <span>Dibuat {formatDateTime(data.created_at)}</span>
          </>
        }
        actions={<Link className="ws-btn ws-btn--outline" href={`/riwayat/${data.case_id}`}>Riwayat</Link>}
      />

      {success && <Alert tone="success" title={success} onClose={() => setSuccess(null)} />}
      {actionError && (
        <Alert tone="error" title={actionError.message} onClose={() => setActionError(null)}>
          {actionError.retry && (
            <button
              type="button"
              className="ws-btn ws-btn--outline ws-btn--sm"
              disabled={decisionBlocked}
              onClick={() => void submit(actionError.retry as CaseDecision)}
            >
              Coba lagi
            </button>
          )}
        </Alert>
      )}

      {linkedTarget !== null && <Alert tone="info" title="Kasus telah dikonsolidasi">
        Riwayat kasus ini tetap tersedia. Lanjutkan validasi melalui <Link href={`/maintenance-case/${linkedTarget}`}>{caseCode(linkedTarget)}</Link>.
      </Alert>}
      {consolidation && <section className="ws-card" aria-label="Evidence konsolidasi">
        <div className="ws-card__head"><h2 className="ws-card__title">Evidence konsolidasi</h2></div>
        <div className="ws-card__body">
          <p>{consolidation.observations} observasi · {consolidation.effective_evidence_count} evidence efektif</p>
          {consolidation.unlinked_observations > 0 && <p>{consolidation.unlinked_observations} observasi belum terhubung dengan identitas review; dihitung terpisah.</p>}
          {consolidation.linked_source_case_ids.length > 0 && <p>Kasus terkait: {consolidation.linked_source_case_ids.map(caseId => <span key={caseId}><Link href={`/maintenance-case/${caseId}`}>{caseCode(caseId)}</Link>{" "}</span>)}</p>}
          {linkedTarget !== null ? <p className="ws-card__hint">Skor aktif mengikuti kasus utama.</p> : policy?.priority_model ? <p className="ws-card__hint">{policy.priority_frequency} identitas evidence digunakan untuk skor P3{consolidation.recurrence ? " (evidence baru setelah referensi)" : ""}.</p> : <p className="ws-card__hint">Skor legacy; kebijakan P3 belum diterapkan pada kasus ini.</p>}
        </div>
      </section>}
      {historicalReplay !== null && <Alert tone="info" title="Evidence historis sudah tercatat">
        Seluruh versi evidence telah tercakup pada kasus selesai <Link href={`/maintenance-case/${historicalReplay}`}>{caseCode(historicalReplay)}</Link>. Validasi Ya tidak tersedia; riwayat tetap dapat ditinjau.
      </Alert>}
      {consolidation?.recurrence && <Alert tone="info" title="Recurrence tercatat">
        Terkait <Link href={`/maintenance-case/${consolidation.recurrence.target_case_id}`}>{caseCode(consolidation.recurrence.target_case_id)}</Link> · {consolidation.recurrence.new_evidence_count} identitas evidence setelah waktu referensi backlog lama. Kasus ini tetap mengikuti validasi tersendiri.
      </Alert>}
      {isPending && !consolidation?.recurrence && <section className="ws-card" aria-label="Kandidat konsolidasi">
        <div className="ws-card__head"><h2 className="ws-card__title">Kandidat konsolidasi</h2></div>
        <div className="ws-card__body">
          <p>Bandingkan seluruh evidence kedua kasus. Ulasan yang sama tidak membuktikan akar masalah yang sama.</p>
          <button type="button" className="ws-btn ws-btn--outline" disabled={submitting || matchLoading || matchSaving} onClick={() => void fetchMatches()}>{matchLoading ? "Memuat kandidat..." : "Cari kandidat kasus"}</button>
          {matchError && <Alert tone="error" title={matchError} />}
          {candidates?.length === 0 && <p>Tidak ada kandidat berdasarkan overlap identitas review.</p>}
          {candidates?.map(candidate => <article key={candidate.target_case_id} className="ws-review">
            <p><Link href={`/maintenance-case/${candidate.target_case_id}`} target="_blank" rel="noopener noreferrer">{caseCode(candidate.target_case_id)} — {candidate.target_title}</Link></p>
            <p>{MATCH_LABELS[candidate.proposal] ?? candidate.proposal} · {LIFECYCLE_LABELS[candidate.lifecycle] ?? candidate.lifecycle}</p>
            <p>{candidate.shared_versions} versi sama · {candidate.shared_identities} identitas sama · {candidate.union_identities} identitas gabungan</p>
            {candidate.eligible_for_confirmation ? <button type="button" className="ws-btn ws-btn--outline" disabled={submitting || matchSaving} onClick={() => { setSelectedMatch(candidate); setReviewed(false); setConfirming(null); }}>Tinjau konsolidasi {caseCode(candidate.target_case_id)}</button> : candidate.eligible_for_recurrence ? <>
              <p>{candidate.post_reference_evidence_count} identitas tambahan setelah waktu referensi {formatDateTime(candidate.recurrence_reference_at ?? "")}. Waktu ini berasal dari pembaruan backlog selesai, bukan bukti waktu perbaikan.</p>
              <button type="button" className="ws-btn ws-btn--outline" disabled={submitting || matchSaving} onClick={() => { setSelectedMatch(candidate); setReviewed(false); setConfirming(null); }}>Tinjau recurrence {caseCode(candidate.target_case_id)}</button>
            </> : <p className="ws-card__hint">Peninjauan saja; tidak dapat dikonsolidasi melalui tindakan ini.</p>}
          </article>)}
          {selectedMatch && <div className="ws-decision" role="group" aria-label="Konfirmasi konsolidasi">
            <p>{selectedMatch.eligible_for_recurrence ? "Catat masalah berulang sebagai kasus terpisah yang terkait dengan" : "Gabungkan kasus ini ke"} {caseCode(selectedMatch.target_case_id)} tanpa menghapus riwayat?</p>
            <label><input type="checkbox" checked={reviewed} disabled={matchSaving} onChange={event => setReviewed(event.target.checked)} /> {selectedMatch.eligible_for_recurrence ? "Saya telah meninjau waktu, evidence baru, dan konteks kedua kasus serta mengonfirmasi masalah berulang." : "Saya telah meninjau seluruh evidence kedua kasus dan mengonfirmasi masalah yang sama."}</label>
            <div className="ws-actions">
              <button type="button" className="ws-btn ws-btn--outline" disabled={matchSaving} onClick={() => { setSelectedMatch(null); setReviewed(false); }}>{selectedMatch.eligible_for_recurrence ? "Batal recurrence" : "Batal konsolidasi"}</button>
              <button type="button" className="ws-btn ws-btn--primary" disabled={!reviewed || matchSaving || submitting} onClick={() => void confirmMatch()}>{matchSaving ? "Menyimpan..." : selectedMatch.eligible_for_recurrence ? "Konfirmasi recurrence" : "Konfirmasi konsolidasi"}</button>
            </div>
          </div>}
        </div>
      </section>}
      <div className="ws-grid">
        <div className="ws-stack">
          <section className="ws-card">
            <div className="ws-card__head"><h2 className="ws-card__title">Ringkasan masalah</h2></div>
            <div className="ws-card__body"><p>{data.ringkasan_masalah}</p></div>
          </section>
          <section className="ws-card">
            <div className="ws-card__head"><h2 className="ws-card__title">Rekomendasi teknis</h2></div>
            <div className="ws-card__body"><p>{data.recommendation || "Belum ada rekomendasi"}</p></div>
          </section>
          <section className="ws-card">
            <div className="ws-card__head">
              <h2 className="ws-card__title">Ulasan terkait</h2>
              <span className="ws-card__hint">{reviews.length} ulasan</span>
            </div>
            <div className="ws-card__body">
              {reviews.length === 0 && <p>Belum ada ulasan terkait.</p>}
              {reviews.map(review => (
                <article key={review.review_id} className="ws-review">
                  <div className="ws-review__meta">
                    <span>{review.sumber || review.source_review_id} · Rating {review.rating}/5 {"★".repeat(Math.max(0, Math.min(5, review.rating)))}</span>
                    <span>{formatDateTime(review.tanggal_ulasan)}</span>
                  </div>
                  <p className="ws-review__text">&ldquo;{review.teks_ulasan}&rdquo;</p>
                </article>
              ))}
            </div>
          </section>
        </div>

        <aside className="ws-stack">
          <section className="ws-card">
            <div className="ws-card__head"><h2 className="ws-card__title">Detail kasus</h2></div>
            <div className="ws-card__body">
              <dl className="ws-info">
                <InfoRow label="Kategori">{data.kategori}</InfoRow>
                <InfoRow label="Modul">{data.modul}</InfoRow>
                <InfoRow label="Fitur">{data.fitur}</InfoRow>
                <InfoRow label="Severity"><SeverityBadge severity={data.severity} /></InfoRow>
                <InfoRow label="Skor prioritas">
                  {linkedTarget !== null ? <Link href={`/maintenance-case/${linkedTarget}`}>Lihat skor kasus utama</Link> : <>
                    <PriorityBar score={data.priority_score} />
                    <span className="ws-card__hint">{Number(data.priority_score).toFixed(2)} / 10 · {priorityLabel(Number(data.priority_score))} {policy?.priority_override_at ? "(manual)" : "(usulan)"}</span>
                    {policy?.priority_override_at && policy.analytical_priority_score != null && <p className="ws-card__hint">Dasar analitis: {Number(policy.analytical_priority_score).toFixed(2)} (severity awal {policy.priority_input_severity}).</p>}
                  </>}
                </InfoRow>
                <InfoRow label="Status">{linkedTarget !== null ? "Terkonsolidasi" : <CaseStatusPill status={data.status_validasi} />}</InfoRow>
              </dl>
            </div>
          </section>
          {data.status_validasi === "Valid" && backlogId !== null && (
            <section className="ws-card">
              <div className="ws-card__head"><h2 className="ws-card__title">Maintenance Backlog</h2></div>
              <div className="ws-card__body">
                <dl className="ws-info">
                  <InfoRow label="ID">{backlogCode(backlogId)}</InfoRow>
                </dl>
                <p><Link className="ws-btn ws-btn--outline" href={`/maintenance-backlog/${backlogId}`}>Lihat Maintenance Backlog</Link></p>
              </div>
            </section>
          )}
        </aside>
      </div>

      <section className="ws-card" aria-label="Keputusan tim maintenance">
        <div className="ws-card__head"><h2 className="ws-card__title">Keputusan tim maintenance</h2></div>
        {linkedTarget !== null ? <p>Validasi dilakukan pada kasus utama.</p> : isPending ? (
          confirming ? (
            <div className="ws-decision" role="group" aria-label="Konfirmasi keputusan">
              <p>{confirming === "Valid" ? "Konfirmasi: teruskan sebagai Valid?" : "Konfirmasi: tandai sebagai Tidak Valid?"}</p>
              <div className="ws-actions">
                <button type="button" className="ws-btn ws-btn--outline" disabled={decisionBlocked} onClick={() => setConfirming(null)}>Batal</button>
                <button
                  type="button"
                  className={`ws-btn ${confirming === "Valid" ? "ws-btn--primary" : "ws-btn--danger"}`}
                  disabled={decisionBlocked}
                  onClick={() => void submit(confirming)}
                >
                  Konfirmasi
                </button>
              </div>
            </div>
          ) : (
            <div className="ws-decision">
              <p>Apakah Maintenance Case ini valid untuk diteruskan menjadi Maintenance Backlog?</p>
              <div className="ws-actions">
                <button type="button" className="ws-btn ws-btn--primary" disabled={decisionBlocked || historicalReplay !== null} onClick={() => { setActionError(null); setConfirming("Valid"); }}>Ya</button>
                <button type="button" className="ws-btn ws-btn--danger" disabled={decisionBlocked} onClick={() => { setActionError(null); setConfirming("Tidak Valid"); }}>Tidak</button>
              </div>
            </div>
          )
        ) : (
          <div className="ws-decision">
            <p>
              Diputuskan <strong>{data.status_validasi}</strong>
              {data.validator?.nama ? ` oleh ${data.validator.nama}` : ""}
              {data.validated_at ? ` pada ${formatDateTime(data.validated_at)}` : ""}.
            </p>
          </div>
        )}
      </section>
    </div>
  );
}

export default function MaintenanceCaseDetailPage() {
  const params = useParams<{ id: string }>();
  const raw = Array.isArray(params?.id) ? params.id[0] : params?.id;
  const id = Number(raw);
  return (
    <RoleGate role="Tim Maintenance">
      {Number.isInteger(id) && id > 0 ? <CaseDetail key={id} id={id} /> : <NotFound />}
    </RoleGate>
  );
}
