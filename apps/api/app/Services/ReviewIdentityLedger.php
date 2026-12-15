<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Identity and content-version ledger for identified CSV uploads.
 * Each original batch row remains an immutable observation. A content version
 * can occur in multiple batches; neither observation time nor review date alone
 * proves which version is the most recent source edit.
 */
final class ReviewIdentityLedger
{
    private static function fingerprint(array $parts): string
    {
        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Call inside the upload transaction, after acquiring the owner row lock. */
    public static function attach(int $userId, string $appKey, array $rows): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Review identity requires an upload transaction.');
        }
        if ($rows === []) {
            return [];
        }
        $appKey = BatchFingerprint::normalizeAppKey($appKey);
        $identities = [];
        $contentHashes = [];
        $now = now();
        foreach ($rows as $i => $row) {
            // CSV is the import namespace, not a claim about the original store.
            $namespace = (string) $row['sumber'];
            $sourceId = (string) $row['source_review_id'];
            $key = self::fingerprint(['identity-v1', $userId, $appKey, $namespace, $sourceId]);
            $identities[$key] = [
                'user_id' => $userId, 'app_key' => $appKey,
                'source_namespace' => $namespace, 'source_review_id' => $sourceId,
                'identity_sha256' => $key, 'first_observed_at' => $now,
            ];
            $contentHashes[$i] = [$key, self::fingerprint([
                'content-v1', (string) $row['teks_ulasan'], (int) $row['rating'],
                (string) $row['tanggal_ulasan'],
            ])];
        }
        $stored = DB::table('review_identity')->whereIn('identity_sha256', array_keys($identities))->get()->keyBy('identity_sha256');
        $missing = array_diff_key($identities, $stored->all());
        if ($missing !== []) {
            DB::table('review_identity')->insert(array_values($missing));
            $stored = DB::table('review_identity')->whereIn('identity_sha256', array_keys($identities))->get()->keyBy('identity_sha256');
        }
        foreach ($identities as $key => $expected) {
            $actual = $stored->get($key);
            if (! $actual || (int) $actual->user_id !== $userId
                || $actual->app_key !== $appKey || $actual->source_namespace !== $expected['source_namespace']
                || $actual->source_review_id !== $expected['source_review_id']) {
                throw new LogicException('Review identity fingerprint conflict.');
            }
        }
        $versions = [];
        $rowKeys = [];
        foreach ($contentHashes as $i => [$key, $hash]) {
            $identityId = (int) $stored->get($key)->identity_id;
            $versionKey = $identityId.':'.$hash;
            $rowKeys[$i] = $versionKey;
            $versions[$versionKey] = [
                'identity_id' => $identityId, 'content_sha256' => $hash,
                'first_observed_at' => $now,
            ];
        }
        $query = fn () => DB::table('review_version')
            ->whereIn('identity_id', array_values(array_unique(array_column($versions, 'identity_id'))))
            ->whereIn('content_sha256', array_values(array_unique(array_column($versions, 'content_sha256'))));
        $index = fn ($records) => $records->keyBy(fn ($v) => $v->identity_id.':'.$v->content_sha256);
        $existing = $index($query()->get());
        $missing = array_diff_key($versions, $existing->all());
        if ($missing !== []) {
            DB::table('review_version')->insert(array_values($missing));
            $existing = $index($query()->get());
        }
        foreach ($rows as $i => &$row) {
            $version = $existing->get($rowKeys[$i]);
            if (! $version) {
                throw new LogicException('Missing review version.');
            }
            $row['review_version_id'] = (int) $version->version_id;
        }
        unset($row);
        return $rows;
    }
}
