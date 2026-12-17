<?php

namespace App\Http\Controllers;

use App\Services\Maintenance\MaintenanceListFilters;
use App\Services\MaintenanceCaseMatching;
use App\Services\PullRequest\PullRequestReviewService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class MaintenanceCaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'status' => 'sometimes|nullable|in:Pending,Valid,Tidak Valid',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'search' => 'sometimes|nullable|string|max:200',
            'kategori' => 'sometimes|nullable|string|max:50',
            'severity' => 'sometimes|nullable|string|max:20',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false, 'message' => 'Parameter tidak valid.',
                'data' => null, 'errors' => $validator->errors(),
            ], 422);
        }

        // AC1 / FR-UC02-01: default daftar case Pending; ?status= opsional.
        // Nilai kosong (mis. ?status=) diperlakukan sebagai default Pending,
        // bukan 422 (hardening W13-01).
        $status = $request->filled('status')
            ? $request->string('status')->toString()
            : 'Pending';

        $query = DB::table('maintenance_case')->orderByDesc('priority_score')->orderBy('case_id')
            ->where('status_validasi', $status)
            ->whereNotIn('case_id', DB::table('maintenance_case_link')->select('source_case_id'));
        $categories = MaintenanceListFilters::options($query, 'kategori');
        MaintenanceListFilters::apply($query, $request->input('search'), $request->input('kategori'), null, $request->input('severity'));
        $page = $query->paginate($request->integer('per_page', 25));

        return response()->json([
            'success' => true, 'message' => 'Daftar maintenance case.',
            'data' => $page->items(), 'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
                'categories' => $categories,
            ],
        ]);
    }

    public function show(Request $request, int $id, MaintenanceCaseMatching $matching): JsonResponse
    {
        $case = DB::table('maintenance_case')->where('case_id', $id)->first();
        if ($case === null) {
            return response()->json([
                'success' => false, 'message' => 'Case tidak ditemukan.', 'data' => null,
            ], 404);
        }
        $reviews = DB::table('ulasan')->whereIn('case_id', $matching->caseIds($id))->orderBy('review_id')->get()
            ->map(function ($r) {
                $r->analysis_result = json_decode($r->analysis_result ?? 'null', true);

                return $r;
            });

        return response()->json([
            'success' => true, 'message' => 'Detail maintenance case.',
            'data' => ['case' => $case, 'reviews' => $reviews, 'consolidation' => $matching->summary($id)],
        ]);
    }

    /**
     * UC06 / Status dan Riwayat (BR-23): timeline Case -> Backlog -> Issue ->
     * PR -> Review. Read-only for both roles; see contracts/uc06-api.md §4.4.
     */
    public function history(int $caseId, PullRequestReviewService $history): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Riwayat maintenance case.',
            'data' => $history->historyForCase($caseId),
        ]);
    }

    public function consolidation(int $id, MaintenanceCaseMatching $matching): JsonResponse
    {
        abort_unless(DB::table('maintenance_case')->where('case_id', $id)->exists(), 404);
        return response()->json(['success' => true, 'data' => $matching->summary($id)]);
    }

    public function matchCandidates(Request $request, int $id, MaintenanceCaseMatching $matching): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $matching->candidates($id, (int) $request->user()->user_id)]);
    }

    public function consolidate(Request $request, int $id, MaintenanceCaseMatching $matching): JsonResponse
    {
        $request->validate([
            'target_case_id' => 'required|integer|min:1',
            'confirmed' => 'required|accepted',
            'evidence_token' => 'required|string|regex:/^[a-f0-9]{64}$/',
        ]);
        return response()->json(['success' => true, 'data' => $matching->confirm(
            $id, $request->integer('target_case_id'), (int) $request->user()->user_id, (string) $request->input('evidence_token')
        )]);
    }

    public function confirmRecurrence(Request $request, int $id, MaintenanceCaseMatching $matching): JsonResponse
    {
        $request->validate([
            'target_case_id' => 'required|integer|min:1',
            'confirmed' => 'required|accepted',
            'evidence_token' => 'required|string|regex:/^[a-f0-9]{64}$/',
        ]);
        return response()->json(['success' => true, 'data' => $matching->confirmRecurrence(
            $id, $request->integer('target_case_id'), (int) $request->user()->user_id, (string) $request->input('evidence_token')
        )]);
    }

    public function validate(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), ['keputusan' => 'required|in:Ya,Tidak']);
        if ($validator->fails()) {
            return response()->json([
                'success' => false, 'message' => 'Keputusan harus Ya atau Tidak.',
                'data' => null, 'errors' => $validator->errors(),
            ], 422);
        }

        $validatorId = $request->user()->user_id;
        $decision = $request->string('keputusan')->toString();

        try {
            // Payload dirakit di dalam transaksi dari nilai yang baru ditulis,
            // tidak membaca ulang tabel setelah commit. 404/409 tidak menulis
            // apa pun, sehingga dikembalikan sebagai sentinel setelah transaksi.
            [$outcome, $payload] = DB::transaction(function () use ($id, $decision, $validatorId) {
                $case = DB::table('maintenance_case')->where('case_id', $id)
                    ->lockForUpdate()->first();
                if ($case === null) {
                    return ['not_found', null];
                }
                if (DB::table('maintenance_case_link')->where('source_case_id', $id)->exists()) {
                    return ['conflict', 'Terkonsolidasi'];
                }
                if ($case->status_validasi !== 'Pending') {
                    return ['conflict', $case->status_validasi];
                }

                if ($decision === 'Ya' && (new MaintenanceCaseMatching())->historicalReplayTarget($id) !== null) {
                    return ['historical_replay', null];
                }
                $status = $decision === 'Ya' ? 'Valid' : 'Tidak Valid';
                $validatedNow = now();
                DB::table('maintenance_case')->where('case_id', $id)->update([
                    'user_id' => $validatorId, 'status_validasi' => $status,
                    'validated_at' => $validatedNow,
                ]);

                if ($decision === 'Tidak') {
                    return ['done', [
                        'case_id' => $id, 'status_validasi' => $status,
                        'validator_id' => $validatorId, 'validated_at' => $validatedNow->format('Y-m-d H:i:s'),
                        'keputusan' => $decision, 'backlog_id' => null,
                    ]];
                }

                // BR-10: UNIQUE(case_id) memastikan tepat satu backlog per case
                $backlogId = DB::table('maintenance_backlog')->insertGetId([
                    'case_id' => $id, 'status' => 'Ready for Development',
                    'created_at' => $validatedNow, 'updated_at' => $validatedNow,
                ], 'backlog_id');

                return ['done', [
                    'case_id' => $id, 'status_validasi' => $status,
                    'validator_id' => $validatorId, 'validated_at' => $validatedNow->format('Y-m-d H:i:s'),
                    'keputusan' => $decision, 'backlog_id' => $backlogId,
                ]];
            });
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            return response()->json([
                'success' => false, 'message' => 'Backlog untuk case ini sudah ada.', 'data' => null,
            ], 409);
        }

        if ($outcome === 'not_found') {
            return response()->json([
                'success' => false, 'message' => 'Case tidak ditemukan.', 'data' => null,
            ], 404);
        }
        if ($outcome === 'historical_replay') {
            return response()->json([
                'success' => false, 'message' => 'Seluruh versi evidence sudah tercatat pada kasus selesai. Tidak dapat membentuk backlog baru.', 'data' => null,
            ], 409);
        }
        if ($outcome === 'conflict') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya case Pending yang dapat divalidasi. Status saat ini: '.$payload.'.',
                'data' => null,
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $decision === 'Ya'
                ? 'Case valid. Backlog dibentuk.'
                : 'Case ditandai tidak valid.',
            'data' => $payload,
        ]);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;

        return str_contains($e->getMessage(), 'UNIQUE constraint failed')
            || str_contains($e->getMessage(), 'unique constraint')
            || str_contains($e->getMessage(), 'Duplicate entry')
            || $sqlState === '23000';
    }
}
