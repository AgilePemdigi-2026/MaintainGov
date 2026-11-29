<?php

namespace Tests\Unit;

use App\Services\BatchFingerprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BatchFingerprintTest extends TestCase
{
    private function rows(): array
    {
        return [
            [
                'source_review_id' => 'review-001',
                'teks_ulasan' => 'Tidak bisa login',
                'rating' => 1,
                'tanggal_ulasan' => '2026-11-01 10:00:00',
                'sumber' => 'csv',
            ],
            [
                'source_review_id' => 'review-002',
                'teks_ulasan' => 'Loading terlalu lama',
                'rating' => 2,
                'tanggal_ulasan' => '2026-11-02 10:00:00',
                'sumber' => 'csv',
            ],
        ];
    }

    public function test_review_order_does_not_change_fingerprint(): void
    {
        $rows = $this->rows();

        $this->assertSame(
            BatchFingerprint::make('jaki', $rows),
            BatchFingerprint::make('jaki', array_reverse($rows))
        );
    }

    public function test_application_identity_changes_fingerprint(): void
    {
        $rows = $this->rows();

        $this->assertNotSame(
            BatchFingerprint::make('jaki', $rows),
            BatchFingerprint::make('sapawarga', $rows)
        );
    }

    public function test_application_key_is_normalized(): void
    {
        $this->assertSame(
            BatchFingerprint::make('jaki', $this->rows()),
            BatchFingerprint::make(' JAKI ', $this->rows())
        );
    }

    public function test_modified_review_changes_fingerprint(): void
    {
        $original = $this->rows();

        $hash = BatchFingerprint::make('jaki', $original);

        foreach ([
            'teks_ulasan' => 'Login sudah berhasil',
            'rating' => 5,
            'tanggal_ulasan' => '2026-11-03 10:00:00',
            'source_review_id' => 'review-003',
        ] as $field => $value) {
            $modified = $original;

            $modified[0][$field] = $value;

            $this->assertNotSame(
                $hash,
                BatchFingerprint::make('jaki', $modified)
            );
        }
    }

    public function test_new_review_changes_fingerprint(): void
    {
        $rows = $this->rows();

        $extended = $rows;

        $extended[] = [
            'source_review_id' => 'review-003',
            'teks_ulasan' => 'Gagal mengunggah dokumen',
            'rating' => 1,
            'tanggal_ulasan' => '2026-11-03 10:00:00',
            'sumber' => 'csv',
        ];

        $this->assertNotSame(
            BatchFingerprint::make('jaki', $rows),
            BatchFingerprint::make('jaki', $extended)
        );
    }

    public function test_duplicate_source_ids_are_rejected(): void
    {
        $rows = $this->rows();

        $rows[1]['source_review_id'] = 'review-001';

        $this->expectException(
            InvalidArgumentException::class
        );

        BatchFingerprint::make('jaki', $rows);
    }

    public function test_invalid_application_identity_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        BatchFingerprint::make(
            'invalid application!',
            $this->rows()
        );
    }

    public function test_empty_dataset_is_rejected(): void
    {
        $this->expectException(
            InvalidArgumentException::class
        );

        BatchFingerprint::make('jaki', []);
    }
}
