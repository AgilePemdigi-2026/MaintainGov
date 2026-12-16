<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Review-only candidates and explicitly confirmed pending-case consolidation.
 * Original case and review rows remain intact. No inferred root-cause equivalence.
 */
final class MaintenanceCaseMatching
{
    private const LINK = 'maintenance_case_link';
    private const RECURRENCE = 'maintenance_case_recurrence';

    private function context(object $case): ?object
    {
        if ($case->batch_id === null || $case->group_key === null) {
            return null;
        }
        return DB::table('analysis_batch')->where('batch_id', $case->batch_id)->first();
    }

    private function sameScope(?object $a, ?object $b): bool
    {
        return $a !== null && $b !== null && $a->app_key !== null && $a->app_key !== ''
            && $a->analysis_version !== null && $a->analysis_version !== ''
            && $a->status_analisis === 'Selesai' && $b->status_analisis === 'Selesai'
            && (int) $a->user_id === (int) $b->user_id
            && $a->app_key === $b->app_key && $a->analysis_version === $b->analysis_version;
    }

    private function rule(object $case): string
    {
        return explode(':cluster_', (string) $case->group_key, 2)[0];
    }

    /** Original source links are intentionally not rewritten. No chains are allowed. */
    public function caseIds(int $caseId): array
    {
        return [$caseId, ...DB::table(self::LINK)->where('target_case_id', $caseId)
            ->orderBy('source_case_id')->pluck('source_case_id')->map(fn ($id) => (int) $id)->all()];
    }

    private function evidence(array $caseIds): array
    {
        $rows = DB::table('ulasan as u')->leftJoin('review_version as v', 'v.version_id', '=', 'u.review_version_id')
            ->leftJoin('review_identity as i', 'i.identity_id', '=', 'v.identity_id')
            ->join('analysis_batch as b', 'b.batch_id', '=', 'u.batch_id')
            ->join('maintenance_case as c', 'c.case_id', '=', 'u.case_id')
            ->whereIn('u.case_id', $caseIds)->orderBy('u.review_id')
            ->get(['u.review_id', 'u.review_version_id', 'u.source_review_id', 'u.sumber', 'v.identity_id',
                'i.user_id as identity_owner', 'i.app_key as identity_app', 'i.source_review_id as identity_source',
                'i.source_namespace', 'b.user_id as batch_owner', 'b.app_key as batch_app',
                'u.batch_id as observation_batch', 'c.batch_id as case_batch']);
        $identities = [];
        $versions = [];
        $unlinked = 0;
        foreach ($rows as $r) {
            if ($r->identity_id === null || $r->review_version_id === null
                || (int) $r->observation_batch !== (int) $r->case_batch
                || (int) $r->identity_owner !== (int) $r->batch_owner || $r->identity_app !== $r->batch_app
                || $r->identity_source !== $r->source_review_id || $r->source_namespace !== $r->sumber) {
                $unlinked++;
                continue;
            }
            $identities[(int) $r->identity_id] = true;
            $versions[(int) $r->review_version_id] = true;
        }
        return ['observations' => $rows->count(), 'identities' => $identities, 'versions' => $versions, 'unlinked' => $unlinked];
    }

    public function summary(int $caseId): array
    {
        $ids = $this->caseIds($caseId);
        $e = $this->evidence($ids);
        $target = DB::table(self::LINK)->where('source_case_id', $caseId)->value('target_case_id');
        $priority = DB::table('maintenance_case')->where('case_id', $caseId)->first(['priority_model', 'priority_frequency', 'priority_input_severity', 'analytical_priority_score', 'priority_score', 'priority_override_by', 'priority_override_at', 'priority_override_previous_score']);
        return ['consolidated_into_case_id' => $target === null ? null : (int) $target,
            'linked_source_case_ids' => array_slice($ids, 1), 'observations' => $e['observations'],
            'unique_linked_identities' => count($e['identities']), 'unlinked_observations' => $e['unlinked'],
            // Unidentified legacy observations cannot be deduplicated safely.
            'effective_evidence_count' => count($e['identities']) + $e['unlinked'],
            'priority' => $priority,
            'historical_replay_of_case_id' => $this->historicalReplayTarget($caseId),
            'recurrence' => DB::table(self::RECURRENCE)->where('source_case_id', $caseId)->first([
                'target_case_id', 'reference_at', 'new_evidence_count', 'confirmed_at',
            ])];
    }

    /** Block only exact-version replay fully covered by one earlier resolved case.
     * Edited identities and new evidence are not classified as exact replay.
     * Uses the persisted owner scope, not the acting team member's identity.
     */
    public function historicalReplayTarget(int $caseId): ?int
    {
        $source = DB::table('maintenance_case')->where('case_id', $caseId)->first();
        if (! $source || $source->status_validasi !== 'Pending' || DB::table(self::RECURRENCE)->where('source_case_id', $caseId)->exists()) return null;
        $a = $this->context($source);
        if (! $this->sameScope($a, $a)) return null;
        $left = $this->evidence($this->caseIds($caseId));
        if ($left['unlinked'] !== 0 || $left['versions'] === []) return null;
        foreach ($this->candidates($caseId, (int) $a->user_id) as $p) {
            if ($p['proposal'] !== 'SHARED_VERSION_REVIEW' || $p['lifecycle'] !== 'RESOLVED_HISTORY_REVIEW_NO_NEW_IDENTITY') continue;
            $target = DB::table('maintenance_case')->where('case_id', $p['target_case_id'])->first();
            if (! $target || $target->status_validasi !== 'Valid') continue;
            $right = $this->evidence($this->caseIds((int) $target->case_id));
            if ($right['unlinked'] === 0 && array_diff_key($left['versions'], $right['versions']) === []) {
                return (int) $target->case_id;
            }
        }
        return null;
    }

    private function describe(object $source, object $target, array $left, array $right): array
    {
        $sharedI = count(array_intersect_key($left['identities'], $right['identities']));
        $sharedV = count(array_intersect_key($left['versions'], $right['versions']));
        $new = count(array_diff_key($left['identities'], $right['identities']));
        $metadata = $this->rule($source) !== '' && $this->rule($source) === $this->rule($target)
            && $source->kategori === $target->kategori && $source->modul === $target->modul
            && $source->fitur === $target->fitur && strtolower($source->severity) === strtolower($target->severity);
        $backlogRow = DB::table('maintenance_backlog')->where('case_id', $target->case_id)->first();
        $backlog = $backlogRow?->status;
        $sourceBacklog = DB::table('maintenance_backlog')->where('case_id', $source->case_id)->exists();
        $sourceLinked = DB::table(self::LINK)->where('source_case_id', $source->case_id)->exists();
        $sourceHasChildren = DB::table(self::LINK)->where('target_case_id', $source->case_id)->exists();
        $targetLinked = DB::table(self::LINK)->where('source_case_id', $target->case_id)->exists();
        $recorded = DB::table(self::RECURRENCE)->where('source_case_id', $source->case_id)->exists();
        $kind = ! $metadata ? 'INCOMPATIBLE_METADATA_REVIEW' : ($sharedV > 0 ? 'SHARED_VERSION_REVIEW' : 'EDITED_IDENTITY_REVIEW');
        $lifecycle = match (true) {
            $target->status_validasi === 'Tidak Valid' => 'REJECTED_HISTORY_REVIEW_ONLY',
            $backlog === 'Selesai' && $new === 0 => 'RESOLVED_HISTORY_REVIEW_NO_NEW_IDENTITY',
            $backlog === 'Selesai' => 'POSSIBLE_RECURRENCE_REVIEW',
            default => 'OPEN_CASE_REVIEW',
        };
        // A human must compare ALL source/target evidence. Shared version is a
        // necessary condition here, never sufficient evidence of same root cause.
        $eligible = $metadata && $sharedV > 0 && $left['unlinked'] === 0 && $right['unlinked'] === 0
            && $source->status_validasi === 'Pending' && $target->status_validasi === 'Pending'
            && $backlog === null && ! $sourceBacklog && ! $sourceLinked && ! $sourceHasChildren && ! $targetLinked && ! $recorded;
        // updated_at is a conservative reference, NOT a verified repair/merge timestamp.
        $reference = $backlog === 'Selesai' ? $backlogRow->updated_at : null;
        $newIds = array_keys(array_diff_key($left['identities'], $right['identities']));
        $dated = [];
        if ($reference !== null && $newIds !== []) {
            $dated = DB::table('ulasan as u')->join('review_version as v', 'v.version_id', '=', 'u.review_version_id')
                ->join('review_identity as i', 'i.identity_id', '=', 'v.identity_id')
                ->where('u.case_id', $source->case_id)->whereIn('i.identity_id', $newIds)
                ->where('u.tanggal_ulasan', '>', $reference)->where('u.tanggal_ulasan', '<=', now())
                ->where('i.first_observed_at', '>', $reference)
                ->orderBy('i.identity_id')->distinct()->pluck('i.identity_id')->map(fn ($id) => (int) $id)->all();
        }
        $recurrenceEligible = $metadata && $sharedV > 0 && $left['unlinked'] === 0 && $right['unlinked'] === 0
            && $source->status_validasi === 'Pending' && $target->status_validasi === 'Valid'
            && $backlog === 'Selesai' && $dated !== [] && ! $sourceBacklog && ! $sourceLinked
            && ! $sourceHasChildren && ! $targetLinked && ! $recorded;
        return ['source_case_id' => (int) $source->case_id, 'target_case_id' => (int) $target->case_id,
            'target_title' => $target->judul_issue, 'proposal' => $kind, 'lifecycle' => $lifecycle,
            'shared_identities' => $sharedI, 'shared_versions' => $sharedV,
            'source_identities' => count($left['identities']), 'target_identities' => count($right['identities']),
            'pairwise_new_identities' => $new, 'union_identities' => count($left['identities'] + $right['identities']),
            'eligible_for_confirmation' => $eligible, 'requires_human_confirmation' => true,
            'eligible_for_recurrence' => $recurrenceEligible, 'recurrence_reference_at' => $reference,
            'post_reference_evidence_count' => count($dated),
            'evidence_token' => hash('sha256', json_encode([
                (int) $source->case_id, (int) $target->case_id, $source->status_validasi, $target->status_validasi,
                $source->group_key, $target->group_key, $source->judul_issue, $target->judul_issue,
                $left, $right, $this->caseIds((int) $target->case_id), $backlog,
                $metadata, $reference, $dated, $recorded, $sourceBacklog, $sourceLinked, $sourceHasChildren, $targetLinked,
                $source->kategori, $source->modul, $source->fitur, $source->severity,
                $target->kategori, $target->modul, $target->fitur, $target->severity,
            ], JSON_THROW_ON_ERROR))];
    }

    public function candidates(int $sourceId, int $actorId): array
    {
        $source = DB::table('maintenance_case')->where('case_id', $sourceId)->firstOrFail();
        $a = $this->context($source);
        if ($a === null) return [];
        abort_unless((int) $a->user_id === $actorId, 403);
        if (! $this->sameScope($a, $a) || DB::table(self::LINK)->where('source_case_id', $sourceId)->exists()) return [];
        $left = $this->evidence([$sourceId]);
        if ($left['identities'] === []) return [];
        // Identity overlap, including previously linked evidence; map to its canonical case.
        $candidateIds = DB::table('ulasan as u')->join('review_version as v', 'v.version_id', '=', 'u.review_version_id')
            ->join('maintenance_case as c', 'c.case_id', '=', 'u.case_id')
            ->join('analysis_batch as b', 'b.batch_id', '=', 'c.batch_id')
            ->leftJoin(self::LINK.' as l', 'l.source_case_id', '=', 'c.case_id')
            ->where('b.user_id', $actorId)->where('b.app_key', $a->app_key)
            ->where('b.analysis_version', $a->analysis_version)->where('b.batch_id', '<', $a->batch_id)
            ->whereIn('v.identity_id', array_keys($left['identities']))
            ->selectRaw('COALESCE(l.target_case_id, c.case_id) AS candidate_id')->distinct()->orderBy('candidate_id')->get();
        $result = [];
        foreach ($candidateIds as $id) {
            $target = DB::table('maintenance_case')->where('case_id', $id->candidate_id)->first();
            if (! $target || (int) $target->case_id === $sourceId || (int) $target->batch_id >= (int) $source->batch_id
                || ! $this->sameScope($a, $this->context($target))) continue;
            $p = $this->describe($source, $target, $left, $this->evidence($this->caseIds((int) $target->case_id)));
            if ($p['shared_identities'] > 0) $result[] = $p;
        }
        usort($result, fn ($x, $y) => [$y['eligible_for_confirmation'], $y['shared_versions'], $y['shared_identities'], -$y['target_case_id']]
            <=> [$x['eligible_for_confirmation'], $x['shared_versions'], $x['shared_identities'], -$x['target_case_id']]);
        return $result;
    }

    public function confirm(int $sourceId, int $targetId, int $actorId, string $token): array
    {
        abort_if($sourceId === $targetId, 422, 'Case sumber dan tujuan harus berbeda.');
        return DB::transaction(function () use ($sourceId, $targetId, $actorId, $token) {
            // Same locking order for concurrent confirmations. UC02 validation
            // locks the same case row before checking the link state.
            $cases = DB::table('maintenance_case')->whereIn('case_id', [$sourceId, $targetId])
                ->orderBy('case_id')->lockForUpdate()->get()->keyBy('case_id');
            $source = $cases->get($sourceId); $target = $cases->get($targetId);
            abort_unless($source && $target, 404);
            $a = $this->context($source); $b = $this->context($target);
            abort_unless($a && $b && (int) $a->user_id === $actorId && (int) $b->user_id === $actorId, 403);
            abort_unless($this->sameScope($a, $b) && (int) $a->batch_id > (int) $b->batch_id, 409, 'Scope atau urutan batch tidak sesuai.');
            $existing = DB::table(self::LINK)->where('source_case_id', $sourceId)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->target_case_id === $targetId, 409, 'Case sudah memiliki tujuan konsolidasi.');
                return $this->summary($targetId);
            }
            $p = $this->describe($source, $target, $this->evidence([$sourceId]), $this->evidence($this->caseIds($targetId)));
            abort_unless($p['eligible_for_confirmation'], 409, 'Case tidak memenuhi syarat konsolidasi Pending.');
            abort_unless(hash_equals($p['evidence_token'], $token), 409, 'Evidence berubah. Tinjau ulang kandidat.');
            DB::table(self::LINK)->insert(['source_case_id' => $sourceId, 'target_case_id' => $targetId,
                'confirmed_by' => $actorId, 'confirmed_at' => now()]);
            $e = $this->evidence($this->caseIds($targetId));
            if ($e['unlinked'] !== 0) throw new \LogicException('Consolidated case has incomplete evidence provenance.');
            MaintenancePriority::writePending($targetId, $target->severity, count($e['identities']));
            return $this->summary($targetId);
        });
    }

    /** Record a human-confirmed recurrence relation, never reopen or merge completed work. */
    public function confirmRecurrence(int $sourceId, int $targetId, int $actorId, string $token): array
    {
        abort_if($sourceId === $targetId, 422, 'Case sumber dan tujuan harus berbeda.');
        return DB::transaction(function () use ($sourceId, $targetId, $actorId, $token) {
            $cases = DB::table('maintenance_case')->whereIn('case_id', [$sourceId, $targetId])
                ->orderBy('case_id')->lockForUpdate()->get()->keyBy('case_id');
            $source = $cases->get($sourceId); $target = $cases->get($targetId);
            abort_unless($source && $target, 404);
            $a = $this->context($source); $b = $this->context($target);
            abort_unless($a && $b && (int) $a->user_id === $actorId && (int) $b->user_id === $actorId, 403);
            abort_unless($this->sameScope($a, $b) && (int) $a->batch_id > (int) $b->batch_id, 409, 'Scope atau urutan batch tidak sesuai.');
            $existing = DB::table(self::RECURRENCE)->where('source_case_id', $sourceId)->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->target_case_id === $targetId && hash_equals($existing->evidence_token, $token), 409, 'Riwayat recurrence sudah tercatat.');
                return $this->summary($sourceId);
            }
            DB::table('maintenance_backlog')->where('case_id', $targetId)->lockForUpdate()->first();
            $p = $this->describe($source, $target, $this->evidence([$sourceId]), $this->evidence($this->caseIds($targetId)));
            abort_unless($p['eligible_for_recurrence'], 409, 'Belum ada evidence yang memenuhi syarat recurrence.');
            abort_unless(hash_equals($p['evidence_token'], $token), 409, 'Evidence berubah. Tinjau ulang kandidat.');
            DB::table(self::RECURRENCE)->insert([
                'source_case_id' => $sourceId, 'target_case_id' => $targetId, 'confirmed_by' => $actorId,
                'reference_at' => $p['recurrence_reference_at'], 'new_evidence_count' => $p['post_reference_evidence_count'],
                'evidence_token' => $token, 'confirmed_at' => now(),
            ]);
            // Only newly eligible, post-reference identities contribute to
            // this recurrence's priority; historical context remains visible.
            MaintenancePriority::writePending($sourceId, $source->severity, $p['post_reference_evidence_count'], true);
            return $this->summary($sourceId);
        }, 3);
    }
}
