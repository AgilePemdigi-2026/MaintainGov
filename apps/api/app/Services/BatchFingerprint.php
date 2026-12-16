<?php

namespace App\Services;

use InvalidArgumentException;

final class BatchFingerprint
{
    public const VERSION = 'canonical-v1';

    public static function normalizeAppKey(string $value): string
    {
        $value = strtolower(trim($value));

        if (! preg_match('/\A[a-z0-9][a-z0-9._-]{0,99}\z/', $value)) {
            throw new InvalidArgumentException(
                'Application identity tidak valid.'
            );
        }

        return $value;
    }

    public static function make(string $appKey, array $rows): string
    {
        $appKey = self::normalizeAppKey($appKey);

        if ($rows === []) {
            throw new InvalidArgumentException(
                'Dataset tidak boleh kosong.'
            );
        }

        $canonicalRows = array_map(
            static fn (array $row): array => [
                'source_review_id' => (string) $row['source_review_id'],
                'teks_ulasan' => (string) $row['teks_ulasan'],
                'rating' => (int) $row['rating'],
                'tanggal_ulasan' => (string) $row['tanggal_ulasan'],
            ],
            $rows
        );

        $ids = array_column(
            $canonicalRows,
            'source_review_id'
        );

        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException(
                'Source review ID tidak boleh ganda.'
            );
        }

        usort(
            $canonicalRows,
            static fn (array $a, array $b): int =>
                strcmp(
                    $a['source_review_id'],
                    $b['source_review_id']
                )
        );

        $payload = json_encode(
            [
                'version' => self::VERSION,
                'app_key' => $appKey,
                'reviews' => $canonicalRows,
            ],
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
        );

        return hash('sha256', $payload);
    }
}
