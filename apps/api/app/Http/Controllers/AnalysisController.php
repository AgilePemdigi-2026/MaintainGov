<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeFeedback;
use App\Services\ApplicationIdentity;
use App\Services\BatchFingerprint;
use App\Services\FeedbackCsv;
use App\Services\ReviewIdentityLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnalysisController extends Controller
{
    public function store(
        Request $request,
        FeedbackCsv $csv
    ): JsonResponse {
        $request->validate([
            'app_key' => 'nullable|string|max:100',
            'file' => [
                'bail',
                'required',
                'file',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ) {
                    if (
                        $value
                        && $value->getSize() > 10_000_000
                    ) {
                        $fail('Ukuran file melebihi batas 10.000.000 byte.');
                    }
                },
            ],
        ]);

        $file = $request->file('file');

        if (strtolower($file->getClientOriginalExtension()) !== 'csv') {
            throw ValidationException::withMessages([
                'file' => 'File harus berekstensi CSV.',
            ]);
        }

        $parsed = $csv->parseWithMetadata(
            $file->getRealPath()
        );

        $rows = $parsed['rows'];

        $appKey = ApplicationIdentity::resolve(
            $request->input('app_key'),
            $parsed['metadata']
        );

        $hash = hash_file(
            'sha256',
            $file->getRealPath()
        );

        $canonical = $appKey === null
            ? null
            : BatchFingerprint::make(
                $appKey,
                $rows
            );

        $defaultKey = $appKey === null
            ? $hash
            : hash(
                'sha256',
                $appKey.':'.$hash
            );

        $key = $request->header(
            'Idempotency-Key',
            $defaultKey
        );

        abort_if(
            ! preg_match(
                '/^[a-zA-Z0-9_-]{1,100}$/',
                $key
            ),
            422,
            'Idempotency-Key tidak valid.'
        );

        $userId = $request->user()->user_id;

        $id = DB::transaction(function () use (
            $userId,
            $file,
            $hash,
            $key,
            $rows,
            $appKey,
            $canonical
        ) {
            DB::table('pengguna_sistem')
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            // Preserve original idempotency behavior.
            $existing = DB::table('analysis_batch')
                ->where('user_id', $userId)
                ->where('request_key', $key)
                ->first();

            if ($existing) {
                abort_if(
                    $existing->source_sha256 !== $hash
                    || $existing->app_key !== $appKey,
                    409,
                    'Request key sudah dipakai untuk payload berbeda.'
                );

                return $existing->batch_id;
            }

            // Check aliases from previously reused batches.
            $alias = DB::table('analysis_request_alias')
                ->where('user_id', $userId)
                ->where('request_key', $key)
                ->first();

            if ($alias) {
                $existing = DB::table('analysis_batch')
                    ->where('user_id', $userId)
                    ->where('batch_id', $alias->batch_id)
                    ->firstOrFail();

                abort_if(
                    $alias->source_sha256 !== $hash
                    || $existing->app_key !== $appKey,
                    409,
                    'Request key sudah dipakai untuk payload berbeda.'
                );

                return $existing->batch_id;
            }

            // Semantic equivalence is not assumed here.
            // Only identical parsed datasets are reused.
            if ($canonical !== null) {
                $existing = DB::table('analysis_batch')
                    ->where('user_id', $userId)
                    ->where('app_key', $appKey)
                    ->where('canonical_sha256', $canonical)
                    ->first();

                if ($existing) {
                    DB::table('analysis_request_alias')->insert([
                        'user_id' => $userId,
                        'batch_id' => $existing->batch_id,
                        'request_key' => $key,
                        'source_sha256' => $hash,
                        'created_at' => now(),
                    ]);

                    return $existing->batch_id;
                }
            }

            $id = DB::table('analysis_batch')->insertGetId([
                'user_id' => $userId,
                'nama_file' => mb_substr(
                    basename(
                        $file->getClientOriginalName()
                    ),
                    0,
                    255
                ),
                'jumlah_data' => count($rows),
                'status_analisis' => 'Diproses',
                'source_sha256' => $hash,
                'request_key' => $key,
                'app_key' => $appKey,
                'canonical_sha256' => $canonical,
                'created_at' => now(),
            ], 'batch_id');

            foreach (array_chunk($rows, 100) as $chunk) {
                if ($appKey !== null) {
                    $chunk = ReviewIdentityLedger::attach($userId, $appKey, $chunk);
                }

                DB::table('ulasan')->insert(
                    array_map(
                        fn ($row) =>
                            ['batch_id' => $id] + $row,
                        $chunk
                    )
                );
            }

            $this->dispatchAnalysis($id, 1);

            return $id;
        });

        $batch = DB::table('analysis_batch')
            ->where('batch_id', $id)
            ->where('user_id', $userId)
            ->firstOrFail();

        return response()->json([
            'data' => $this->snapshot($batch),
        ], 202);
    }

    private function dispatchAnalysis(int $id, int $attempt): void
    {
        $queue = config('queue.default');
        $driver = config("queue.connections.{$queue}.driver");
        $queueConnection = config("queue.connections.{$queue}.connection")
            ?: DB::getDefaultConnection();

        // The existing synchronous path and a database queue on the same
        // connection participate in the transaction. Other transports must
        // not expose a job until the batch and its reviews are committed.
        if (
            $driver === 'sync'
            || ($driver === 'database' && $queueConnection === DB::getDefaultConnection())
        ) {
            AnalyzeFeedback::dispatch($id, $attempt)->beforeCommit();

            return;
        }

        AnalyzeFeedback::dispatch($id, $attempt)->afterCommit();
    }

    private function owned(Request $request, int $id): object
    {
        return DB::table('analysis_batch')->where('batch_id', $id)
            ->where('user_id', $request->user()->user_id)->firstOrFail();
    }

    private function snapshot(object $batch): array
    {
        return ['batch_id' => $batch->batch_id, 'status' => $batch->status_analisis,
            'review_count' => $batch->jumlah_data, 'attempt' => $batch->attempt,
            'started_at' => $batch->started_at, 'completed_at' => $batch->completed_at,
            'error' => $batch->error_message,
            'analysis_version' => $batch->analysis_version,
            'app_key' => $batch->app_key ?? null];
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $batch = $this->owned($request, $id);
        $reviews = DB::table('ulasan')->where('batch_id', $id)->orderBy('review_id')->get()
            ->map(function ($r) {
                $r->analysis_result = json_decode($r->analysis_result ?? 'null', true);

                return $r;
            });
        $cases = DB::table('maintenance_case')->where('batch_id', $id)->orderByDesc('priority_score')->get();

        return response()->json(['data' => $this->snapshot($batch) + ['reviews' => $reviews, 'cases' => $cases]]);
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $batch = $this->owned($request, $id);

        return response()->json(['data' => $this->snapshot($batch) + [
            'case_count' => DB::table('maintenance_case')->where('batch_id', $id)->count(),
        ]]);
    }

    public function reviews(Request $request, int $id): JsonResponse
    {
        $this->owned($request, $id);
        $request->validate(['case_id' => 'sometimes|integer|min:1']);
        $query = DB::table('ulasan')->where('batch_id', $id)->orderBy('review_id');
        if ($request->has('case_id')) {
            $caseId = $request->integer('case_id');
            abort_unless(DB::table('maintenance_case')->where('batch_id', $id)->where('case_id', $caseId)->exists(), 404);
            $query->where('case_id', $caseId);
        }

        return $this->page($query, $request, true);
    }

    public function cases(Request $request, int $id): JsonResponse
    {
        $this->owned($request, $id);

        return $this->page(DB::table('maintenance_case')->where('batch_id', $id)
            ->orderByDesc('priority_score')->orderBy('case_id'), $request);
    }

    private function page(Builder $query, Request $request, bool $decodeReviews = false): JsonResponse
    {
        $request->validate(['page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $page = $query->paginate($request->integer('per_page', 25));
        if ($decodeReviews) {
            $page->setCollection($page->getCollection()->map(function (object $review): object {
                $review->analysis_result = json_decode($review->analysis_result ?? 'null', true);

                return $review;
            }));
        }

        return response()->json(['data' => $page->items(), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $this->owned($request, $id);
        DB::transaction(function () use ($id) {
            $batch = DB::table('analysis_batch')->where('batch_id', $id)->lockForUpdate()->first();
            abort_unless($batch->status_analisis === 'Gagal', 409, 'Hanya batch gagal yang dapat diulang.');
            abort_if($batch->attempt >= 10, 409, 'Batas pengulangan tercapai.');
            $newAttempt = $batch->attempt + 1;
            DB::table('analysis_batch')->where('batch_id', $id)->update([
                'status_analisis' => 'Diproses', 'started_at' => null, 'completed_at' => null,
                'error_message' => null, 'attempt' => $newAttempt,
            ]);
            $this->dispatchAnalysis($id, $newAttempt);
        });

        return response()->json(['data' => $this->snapshot(DB::table('analysis_batch')->where('batch_id', $id)->first())], 202);
    }
}
