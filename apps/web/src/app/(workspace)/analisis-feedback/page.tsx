"use client";

import { useEffect, useRef, useState } from "react";
import type { FormEvent } from "react";
import { useRouter } from "next/navigation";
import { ApiError, apiFetch } from "@/lib/api";
import type { BatchSnapshot, BatchStatus } from "@/lib/analysis-types";
import AnalysisResults from "@/components/analysis-results";
import { PageHeader } from "@/components/workspace/ui";
import { useSession } from "@/components/workspace/session";

const MAX_CSV_BYTES = 10_000_000;

const APPLICATION_OPTIONS = [
  {
    "label": "Tangerang LIVE",
    "value": "tangerang-live"
  },
  {
    "label": "JAKI",
    "value": "id.go.jakarta.smartcity.jaki"
  },
  {
    "label": "Sapawarga",
    "value": "com.sapawarga.jds"
  }
];

async function sha256(value: BufferSource) {
  if (!globalThis.crypto?.subtle) {
    throw new Error(
      "Gunakan HTTPS atau localhost untuk mengunggah dataset secara aman."
    );
  }
  const digest = await globalThis.crypto.subtle.digest("SHA-256", value);
  return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, "0")).join("");
}

export default function AnalisisFeedbackPage() {
  const router = useRouter();
  const { user, handleError } = useSession();
  const [file, setFile] = useState<File | null>(null);
  const [appSelection, setAppSelection] = useState("");
  const [customAppKey, setCustomAppKey] = useState("");
  const fileInput = useRef<HTMLInputElement>(null);
  const [batchId, setBatchId] = useState<number | null>(null);
  const [batch, setBatch] = useState<BatchSnapshot | BatchStatus | null>(null);
  const [busy, setBusy] = useState(false);
  const [awaitingStatus, setAwaitingStatus] = useState(false);
  const [initialStatusChecked, setInitialStatusChecked] = useState(false);
  const [error, setError] = useState("");
  const [reusedBatch, setReusedBatch] = useState(false);
  const [pollError, setPollError] = useState("");
  const [pollAttempt, setPollAttempt] = useState(0);
  const [refresh, setRefresh] = useState(0);
  const [progress, setProgress] = useState(0);
  const submitting = useRef(false);
  const statusRequest = useRef<AbortController | null>(null);

  useEffect(() => {
    if (user.role !== "Tim Maintenance") router.replace("/maintenance-backlog");
  }, [user.role, router]);

  useEffect(() => {
    const id = Number(new URLSearchParams(window.location.search).get("batch"));
    if (Number.isSafeInteger(id) && id > 0) {
      setAwaitingStatus(true);
      setBatchId(id);
    }
    setInitialStatusChecked(true);
  }, []);

  useEffect(() => {
    if (user.role !== "Tim Maintenance" || !batchId) return;
    let failures = 0;
    let timer: ReturnType<typeof setTimeout>;
    const controller = new AbortController();
    statusRequest.current = controller;
    const poll = async () => {
      if (controller.signal.aborted) return;
      try {
        const { data } = await apiFetch<{ data: BatchStatus }>("/analysis-batches/" + batchId + "/status", { signal: controller.signal });
        if (controller.signal.aborted) return;
        setBatch(data); setAwaitingStatus(false); setPollError(""); setPollAttempt(0); failures = 0;
        if (data.status === "Diproses") timer = setTimeout(poll, 2000);
      } catch (e) {
        if (controller.signal.aborted) return;
        if (e instanceof ApiError && e.status === 401) { router.replace("/login"); return; }

        if (e instanceof ApiError && (e.status === 403 || e.status === 404)) {
          const url = new URL(window.location.href);
          url.searchParams.delete("batch");
          window.history.replaceState(
            null, "", url.pathname + url.search + url.hash
          );

          setBatch(null);
          setBatchId(null);
          setAwaitingStatus(false);
          setPollError("");
          setPollAttempt(0);
          setReusedBatch(false);
          setError("Batch tidak ditemukan atau tidak dapat diakses.");
          return;
        }

        failures += 1;
        const retryable = !(e instanceof ApiError) || e.status >= 500 || e.status === 429;
        setPollAttempt(retryable ? failures : 5);
        setPollError(e instanceof Error ? e.message : "Tidak dapat mengambil status.");
        if (failures < 5 && retryable) {
          timer = setTimeout(poll, Math.min(1000 * 2 ** failures, 15000));
        }
      }
    };
    void poll();
    return () => { clearTimeout(timer); controller.abort(); };
  }, [batchId, user.role, router, refresh]);

  // Progres ini murni tampilan frontend: backend hanya mengirim status batch,
  // jadi bar bergerak bertahap sampai 92% lalu menjadi 100% saat status selesai.
  const progressActive = busy || batch?.status === "Diproses";
  const uploadLocked =
    !initialStatusChecked ||
    busy ||
    awaitingStatus ||
    batch?.status === "Diproses";
  useEffect(() => {
    if (!progressActive) {
      setProgress(batch?.status === "Selesai" || batch?.status === "Gagal" ? 100 : 0);
      return;
    }
    setProgress(current => (current < 5 ? 5 : current));
    const timer = setInterval(() => {
      setProgress(current => (current >= 92 ? 92 : Math.min(92, current + Math.max(0.8, (92 - current) * 0.07))));
    }, 400);
    return () => clearInterval(timer);
  }, [progressActive, batch?.status]);

  function showError(e: unknown, fallback: string) {
    setError(handleError(e, fallback));
  }

  function selectFile(selected: File | null) {
    setError(""); setFile(null); setProgress(0);
    if (!selected) return;
    if (!selected.name.toLowerCase().endsWith(".csv")) { setError("Pilih file CSV."); return; }
    if (selected.size > MAX_CSV_BYTES) { setError("Maksimum ukuran CSV adalah 10 MB (10.000.000 byte)."); return; }
    setFile(selected);
  }

  function changeApplication(value: string) {
    setError("");
    setAppSelection(value);
  }

  function changeCustomApplication(value: string) {
    setError("");
    setCustomAppKey(value);
  }

  async function upload(e: FormEvent) {
    e.preventDefault();
    if (!file || submitting.current || uploadLocked) return;
    const appKey = appSelection === "__custom"
      ? customAppKey.trim().toLowerCase()
      : appSelection;

    if (
      appSelection === "__custom"
      && !/^[a-z0-9][a-z0-9._-]{0,99}$/.test(appKey)
    ) {
      setError("ID aplikasi wajib diisi dan hanya boleh menggunakan huruf, angka, titik, garis bawah, atau tanda hubung.");
      return;
    }

    submitting.current = true; setBusy(true); setError(""); setReusedBatch(false); setProgress(0);
    try {
      const form = new FormData(); form.append("file", file);

      if (appKey) {
        form.append("app_key", appKey);
      }
      // Derive the same key even if the user reselects the file or retries after a lost response.
      const fileHash = await sha256(await file.arrayBuffer());
      const requestKey = appKey ? await sha256(new TextEncoder().encode(`${appKey}:${fileHash}`)) : fileHash;
      const { data } = await apiFetch<{ data: BatchSnapshot }>("/analysis-batches", {
        method: "POST", body: form, headers: { "Idempotency-Key": requestKey },
      });
      statusRequest.current?.abort();
      window.history.replaceState(null, "", "?batch=" + data.batch_id);
      setReusedBatch(data.batch_id === batchId);
      setAwaitingStatus(true); setBatch(data); setBatchId(data.batch_id);
      setPollError(""); setPollAttempt(0); setRefresh(value => value + 1);
    } catch (e) {
      if (e instanceof ApiError && e.status === 422 && e.validationErrors?.file?.length) {
        setFile(null);

        if (fileInput.current) {
          fileInput.current.value = "";
        }
      }
      showError(e, "Unggahan gagal.");
    }
    finally { submitting.current = false; setBusy(false); }
  }

  async function retry() {
    if (
      !batchId ||
      submitting.current ||
      awaitingStatus ||
      batch?.status !== "Gagal"
    ) return;
    submitting.current = true; setBusy(true); setError(""); setProgress(0);
    try {
      await apiFetch("/analysis-batches/" + batchId + "/retry", { method: "POST" });
      statusRequest.current?.abort();
      setAwaitingStatus(true);
      setBatch(value => value ? { ...value, status: "Diproses", error: null, attempt: value.attempt + 1 } : null);
      setRefresh(value => value + 1);
    } catch (e) { showError(e, "Pengulangan gagal."); }
    finally { submitting.current = false; setBusy(false); }
  }

  if (user.role !== "Tim Maintenance") {
    return <div className="ws-content"><p>Mengalihkan ke halaman Maintenance Backlog...</p></div>;
  }

  const processing = batch?.status === "Diproses";
  const statusTone = batch?.status === "Selesai" ? "done" : batch?.status === "Diproses" ? "ready" : "muted";

  return (
    <div className="ws-content">
      <PageHeader
        crumbs={[{ label: "Tim Maintenance" }, { label: "Analisis Feedback" }]}
        title="Analisis Feedback"
        meta="Unggah dataset ulasan untuk mengidentifikasi masalah dan membantu tim menentukan prioritas maintenance."
      />

      <section className="ws-card" aria-label="Unggah dataset feedback">
        <div className="ws-card__head">
          <div>
            <h2 className="ws-card__title">Unggah Dataset</h2>
            <p className="ws-card__hint">Pilih file CSV untuk memulai analisis feedback.</p>
          </div>
        </div>
        <div className="ws-card__body">
          <form onSubmit={upload}>

            <div style={{
              display: "grid",
              gap: "8px",
              marginBottom: "16px"
            }}>
              <label htmlFor="feedback-application">
                <strong>Aplikasi sumber feedback</strong>
              </label>

              <select
                id="feedback-application"
                value={appSelection}
                disabled={uploadLocked}
                onChange={e => changeApplication(e.target.value)}
                style={{
                  width: "100%",
                  minWidth: 0,
                  padding: "10px 12px",
                  border: "1px solid #CBD5E1",
                  borderRadius: "8px",
                  font: "inherit",
                  background: "transparent",
                  color: "inherit"
                }}
              >
                <option value="">
                  Deteksi dari metadata CSV
                </option>

                {APPLICATION_OPTIONS.map(option => (
                  <option
                    key={option.value}
                    value={option.value}
                  >
                    {option.label}
                  </option>
                ))}

                <option value="__custom">
                  Aplikasi lainnya
                </option>
              </select>

              {appSelection === "__custom" && (
                <>
                  <label htmlFor="custom-app-key">
                    ID aplikasi lainnya
                  </label>

                  <input
                    id="custom-app-key"
                    type="text"
                    value={customAppKey}
                    maxLength={100}
                    disabled={uploadLocked}
                    onChange={e => changeCustomApplication(e.target.value)}
                    placeholder="contoh: layanan-publik"
                    style={{
                      width: "100%",
                      minWidth: 0,
                      boxSizing: "border-box",
                      padding: "10px 12px",
                      border: "1px solid #CBD5E1",
                      borderRadius: "8px",
                      font: "inherit"
                    }}
                  />
                </>
              )}

              <small className="ws-card__hint">
                Pilih aplikasi sesuai sumber ulasan.
                Identitas harus cocok dengan metadata CSV
                jika tersedia. Mode otomatis tanpa metadata
                tetap mendukung CSV lama, tetapi canonical
                dataset deduplication tidak diterapkan.
              </small>
            </div>

            <div className="analysis-dropzone">
              <span className="analysis-file-icon" aria-hidden="true">⇧</span>
              <label htmlFor="feedback-file"><strong>Dataset feedback CSV</strong></label>
              <span>{file ? `${file.name} · ${(file.size / 1024).toFixed(1)} KB` : "Pilih file dari perangkat kamu"}</span>
              <small>Format CSV UTF-8 · Maksimum 10 MB (10.000.000 byte) · 10.000 ulasan</small>
              <input ref={fileInput} id="feedback-file" type="file" accept=".csv" disabled={uploadLocked}
                onChange={e => selectFile(e.target.files?.[0] ?? null)} />
            </div>

            <p className="analysis-format-note">
              Satu aplikasi per CSV. Kolom wajib: <strong>reviewId, Review Teks, rating, date</strong> atau alias seperti <strong>review_id, content, score, at</strong>. Tanggal: YYYY-MM-DD HH:MM:SS, YYYY-MM-DD, atau ISO 8601 dengan detik.
            </p>

            <button className="ws-btn ws-btn--primary" type="submit" disabled={!file || uploadLocked}>
              {busy ? "Mengirim..." : "Analisis feedback"}
            </button>
          </form>
        </div>
      </section>

      {busy && !batch && (
        <section className="ws-card" role="status" aria-live="polite" aria-label="Mengunggah dataset">
          <div className="ws-card__body">
            <div className="ws-progress">
              <div className="ws-progress__head">
                <span>Mengunggah dataset...</span>
                {file && <span className="ws-progress__value">{Math.round(progress)}% · {file.name}</span>}
              </div>
              <div className="ws-progress__track" role="progressbar" aria-label="Mengunggah dataset"
                aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(progress)}>
                <span className="ws-progress__bar" style={{ width: `${progress}%` }} />
              </div>
              <p className="ws-progress__hint">File sedang dikirim dan divalidasi. Jangan tutup halaman ini.</p>
            </div>
          </div>
        </section>
      )}

      {error && <p className="analysis-error" role="alert">{error}</p>}
      {reusedBatch && <p className="analysis-description" role="status">Unggahan ini membuka kembali batch yang sama.</p>}
      {pollError && (
        <p className="analysis-error" role="alert">
          {pollError}{" "}
          {pollAttempt < 5 ? "Status akan dicoba kembali jika gangguan bersifat sementara." : "Pembaruan otomatis dijeda."}{" "}
          <button type="button" className="ws-link-btn" onClick={() => setRefresh(value => value + 1)}>Cek status sekarang</button>
        </p>
      )}

      {batch && (
        <section className="ws-card" aria-live="polite">
          <div className="ws-card__head">
            <div>
              <h2 className="ws-card__title">Batch #{batch.batch_id} · {batch.status}</h2>
              <p className="ws-card__hint">{batch.review_count} ulasan · Percobaan {batch.attempt}</p>
              <p className="ws-card__hint">
                Aplikasi: {
                  APPLICATION_OPTIONS.find(
                    option => option.value === batch.app_key
                  )?.label
                  ?? batch.app_key
                  ?? "Belum teridentifikasi (legacy)"
                }
              </p>
            </div>
            <span className={`ws-pill ws-pill--${statusTone}`}>{batch.status}</span>
          </div>
          <div className="ws-card__body">
            <div className={`ws-progress ws-progress--${batch.status === "Selesai" ? "done" : batch.status === "Gagal" ? "error" : "active"}`}>
              <div className="ws-progress__head">
                <span>
                  {processing
                    ? "Menganalisis feedback..."
                    : batch.status === "Selesai"
                      ? "Analisis selesai"
                      : "Analisis gagal"}
                </span>
                <span className="ws-progress__value">
                  {processing ? `${Math.round(progress)}% · ${batch.review_count} ulasan` : batch.status === "Selesai" ? "100%" : "Gagal"}
                </span>
              </div>
              <div
                className="ws-progress__track"
                role="progressbar"
                aria-label="Progres analisis feedback"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={processing ? Math.round(progress) : 100}
                aria-valuetext={processing ? `${Math.round(progress)}%` : batch.status === "Selesai" ? "Selesai" : "Gagal"}
              >
                <span
                  className={`ws-progress__bar${processing ? "" : batch.status === "Selesai" ? " ws-progress__bar--done" : " ws-progress__bar--error"}`}
                  style={processing ? { width: `${progress}%` } : undefined}
                />
              </div>
              {processing && (
                <p className="ws-progress__hint">Progres perkiraan selama analisis berjalan. Status diperbarui otomatis setiap 2 detik.</p>
              )}
            </div>

            {batch.status === "Gagal" && (
              <div>
                <p className="analysis-error" role="alert">{batch.error}</p>
                <button className="ws-btn ws-btn--primary" disabled={busy || awaitingStatus} onClick={retry}>Coba ulang analisis</button>
              </div>
            )}

            {batch.status === "Selesai" && "case_count" in batch && (
              <>
                <p role="status" className="analysis-description">
                  Feedback berhasil diproses.{" "}
                  {batch.case_count === 0
                    ? "Tidak ada kandidat case yang teridentifikasi."
                    : batch.case_count + " kandidat case Pending terbentuk."}
                </p>
                <p className="analysis-format-note">Versi analisis: {batch.analysis_version}</p>
                <AnalysisResults key={batch.batch_id} batchId={batch.batch_id} />
              </>
            )}
          </div>
        </section>
      )}
    </div>
  );
}
