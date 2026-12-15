<?php

namespace App\Jobs;

use App\Services\MaintenanceCaseMatching;
use App\Services\MaintenancePriority;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class AnalyzeFeedback implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public ?int $attempt = null;

    /**
     * @param  int  $batchId  The analysis batch to process.
     * @param  int|null  $attempt  The attempt number at dispatch time.
     *                             Used as a guard so that a stale worker from an
     *                             earlier attempt cannot overwrite a newer one.
     *                             Binds to the active attempt when claiming
     *                             previously queued jobs that lack this field.
     */
    public function __construct(
        public int $batchId,
        ?int $attempt = null,
    ) {
        $this->attempt = $attempt;
    }

    public function handle(): void
    {
        // ── Claim phase ────────────────────────────────────────────────
        // Atomically verify the batch is still in 'Diproses', the attempt
        // matches, and no other worker has started processing yet.
        $claimed = DB::transaction(function () {
            $b = DB::table('analysis_batch')
                ->where('batch_id', $this->batchId)
                ->lockForUpdate()
                ->first();

            if (! $b
                || $b->status_analisis !== 'Diproses'
                || $b->started_at !== null
                || ($this->attempt !== null && (int) $b->attempt !== $this->attempt)
            ) {
                return false;
            }

            $this->attempt ??= (int) $b->attempt;
            DB::table('analysis_batch')
                ->where('batch_id', $this->batchId)
                ->update(['started_at' => now()]);

            return true;
        });

        if (! $claimed) {
            return;
        }

        try {
            // ── Call FastAPI ────────────────────────────────────────────
            $reviews = DB::table('ulasan')
                ->where('batch_id', $this->batchId)
                ->orderBy('review_id')
                ->get();

            $batch = DB::table('analysis_batch')->where('batch_id', $this->batchId)->firstOrFail();
            $http = Http::connectTimeout(5)->timeout(config('services.analysis.timeout'));
            // Cache partition comes from trusted persisted batch ownership, not
            // an arbitrary browser header. Legacy/unidentified batches bypass it.
            $appSecret = (string) config('app.key');
            if ($batch->app_key !== null && $appSecret !== '') {
                $scope = hash_hmac('sha256', json_encode([
                    'inference-scope-v1', (int) $batch->user_id, $batch->app_key,
                ], JSON_THROW_ON_ERROR), $appSecret);
                $http = $http->withHeaders(['X-MG-Inference-Scope' => $scope]);
            }
            $httpResponse = $http->post(
                    rtrim(config('services.analysis.url'), '/').'/internal/v1/analyze',
                    [
                        'schema_version' => '1.0',
                        'batch_id' => $this->batchId,
                        'reviews' => $reviews->map(fn ($r) => [
                            'review_id' => $r->review_id,
                            'text' => $r->teks_ulasan,
                            'rating' => $r->rating,
                        ])->all(),
                    ],
                );

            // Throw on non-2xx status (ConnectionException, RequestException).
            $httpResponse->throw();

            $response = $httpResponse->json();

            if (! is_array($response)) {
                throw new \RuntimeException('Analysis service returned non-JSON or empty body.');
            }

            // ── Validate response contract ─────────────────────────────
            Validator::make($response, [
                'schema_version' => 'required|in:1.0',
                'batch_id' => 'required|integer|in:'.$this->batchId,
                'analysis_version' => 'required|string|max:50',
                'results' => 'present|array',
                'cases' => 'present|array',
                'results.*.review_id' => 'required|integer|distinct',
                'results.*.kategori' => 'required|string|max:50',
                'results.*.sentimen' => 'required|in:positive,negative,neutral',
                'cases.*.group_key' => 'required|string|max:100|distinct',
                'cases.*.member_review_ids' => 'required|array|min:1',
                'cases.*.member_review_ids.*' => 'required|integer',
                'cases.*.judul' => 'required|string|max:200',
                'cases.*.ringkasan' => 'required|string',
                'cases.*.category' => 'required|string|max:50',
                'cases.*.severity' => 'required|in:low,medium,high',
                'cases.*.module' => 'nullable|string|max:100',
                'cases.*.feature' => 'nullable|string|max:100',
                'cases.*.recommendation' => 'nullable|string',
                'cases.*.priority_score' => 'required|numeric|between:0,10',
            ])->validate();

            // ── Verify review-ID completeness ──────────────────────────
            $ids = $reviews->pluck('review_id')->sort()->values()->all();
            $actual = array_column($response['results'], 'review_id');
            sort($actual);

            if ($ids !== $actual) {
                throw new \RuntimeException('Review IDs in response differ from request.');
            }

            // ── Verify case members are valid and unique ───────────────
            $members = [];
            foreach ($response['cases'] as $c) {
                foreach ($c['member_review_ids'] as $id) {
                    if (! in_array($id, $ids, true) || isset($members[$id])) {
                        throw new \RuntimeException('Invalid or repeated case member.');
                    }
                    $members[$id] = true;
                }
            }

            // ── Commit phase (with attempt guard) ──────────────────────
            // Re-verify that no retry has superseded this attempt before
            // persisting results.  This prevents a slow worker from
            // overwriting a newer attempt's results.
            DB::transaction(function () use ($response) {
                $b = DB::table('analysis_batch')
                    ->where('batch_id', $this->batchId)
                    ->lockForUpdate()
                    ->first();

                if ($b->status_analisis !== 'Diproses'
                    || (int) $b->attempt !== $this->attempt
                ) {
                    return; // Superseded by a newer attempt — discard silently.
                }

                foreach ($response['results'] as $r) {
                    DB::table('ulasan')
                        ->where('batch_id', $this->batchId)
                        ->where('review_id', $r['review_id'])
                        ->update(['analysis_result' => json_encode($r, JSON_THROW_ON_ERROR)]);
                }

                foreach ($response['cases'] as $c) {
                    $caseId = DB::table('maintenance_case')->insertGetId([
                        'batch_id' => $this->batchId,
                        'group_key' => $c['group_key'],
                        'judul_issue' => $c['judul'],
                        'kategori' => $c['category'],
                        'modul' => $c['module'] ?? 'Unknown',
                        'fitur' => $c['feature'] ?? 'Unknown',
                        'severity' => $c['severity'],
                        'priority_score' => $c['priority_score'],
                        'ringkasan_masalah' => $c['ringkasan'],
                        'recommendation' => $c['recommendation'] ?? null,
                        'status_validasi' => 'Pending',
                        'created_at' => now(),
                    ], 'case_id');

                    DB::table('ulasan')
                        ->where('batch_id', $this->batchId)
                        ->whereIn('review_id', $c['member_review_ids'])
                        ->update(['case_id' => $caseId]);

                    // The FastAPI score is retained in the wire contract for
                    // legacy compatibility, not as the identified-case policy.
                    if ($b->app_key !== null && $b->app_key !== '') {
                        $evidence = (new MaintenanceCaseMatching())->summary((int) $caseId);
                        if ($evidence['unlinked_observations'] !== 0 || $evidence['observations'] !== count($c['member_review_ids'])) {
                            throw new \LogicException('Identified case has incomplete evidence provenance.');
                        }
                        MaintenancePriority::writePending((int) $caseId, $c['severity'], $evidence['unique_linked_identities']);
                    }
                }

                DB::table('analysis_batch')
                    ->where('batch_id', $this->batchId)
                    ->update([
                        'status_analisis' => 'Selesai',
                        'tanggal_analisis' => now(),
                        'completed_at' => now(),
                        'error_message' => null,
                        'analysis_version' => $response['analysis_version'],
                    ]);
            });
        } catch (\Throwable $e) {
            $this->failed($e);
            report($e);
        }
    }

    /**
     * Mark the batch as failed.
     *
     * Guarded by attempt: only the current attempt may transition to Gagal.
     */
    public function failed(?\Throwable $e): void
    {
        if ($this->attempt === null) {
            return;
        }
        DB::table('analysis_batch')
            ->where('batch_id', $this->batchId)
            ->where('status_analisis', 'Diproses')
            ->where('attempt', $this->attempt)
            ->update([
                'status_analisis' => 'Gagal',
                'completed_at' => now(),
                'error_message' => 'Analisis gagal. Periksa layanan analisis, lalu coba ulang.',
            ]);
    }
}
