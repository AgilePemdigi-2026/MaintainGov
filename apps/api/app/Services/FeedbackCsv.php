<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class FeedbackCsv
{
    private const ALIASES = [
        'reviewId' => ['reviewid', 'review_id', 'id'],
        'Review Teks' => ['review teks', 'text', 'content', 'review', 'comment', 'teks_ulasan', 'review_text'],
        'rating' => ['rating', 'score', 'stars'],
        'date' => ['date', 'at', 'created_at', 'review_date', 'tanggal_ulasan'],
    ];

    private function normalizeDate(string $value): ?string
    {
        // Preserve source-local naive timestamps. Date-only input is stored at
        // midnight as a representation convention; explicit offsets become UTC.
        foreach (['Y-m-d H:i:s', 'Y-m-d\\TH:i:s', 'Y-m-d', 'Y-m-d\\TH:i:sP'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $value, new \DateTimeZone('UTC'));
            if ($date && $date->format($format) === $value) {
                return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        if (str_ends_with($value, 'Z')) {
            return $this->normalizeDate(substr($value, 0, -1).'+00:00');
        }
        return null;
    }

    public function parse(string $path): array
    {
        return $this->parseWithMetadata($path)['rows'];
    }

    public function parseWithMetadata(string $path): array
    {
        $raw = file_get_contents($path);
        $fail = fn (string $message) => throw ValidationException::withMessages(['file' => 'Struktur CSV tidak sesuai. '.$message]);
        if (! $raw || ! mb_check_encoding($raw, 'UTF-8')) {
            $fail('CSV kosong atau encoding bukan UTF-8.');
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $raw));
        rewind($stream);
        try {
            $header = fgetcsv($stream, null, ',', '"', '');
            $header = $header ? array_map(fn ($v) => mb_strtolower(trim($v ?? ''), 'UTF-8'), $header) : [];
            if (! $header || in_array('', $header, true) || count($header) !== count(array_unique($header))) {
                $fail('Nama kolom tidak boleh kosong atau ganda.');
            }
            $mapping = [];
            foreach (self::ALIASES as $field => $aliases) {
                $matches = array_values(array_intersect($header, $aliases));
                if (count($matches) !== 1) {
                    $fail('Kolom wajib: reviewId, Review Teks, rating, date (atau alias yang didukung). Kolom '.$field.' hilang atau ambigu.');
                }
                $mapping[$field] = $matches[0];
            }
            $rows = [];
            $seen = [];
            $appValues = [];
            // One app per file. Optional metadata is checked if present; legacy
            // CSVs remain valid. Application metadata is returned separately.
            $appColumns = array_intersect($header, ['app_id', 'app_name', 'package_name']);
            while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header)) {
                    $fail('Jumlah kolom pada salah satu baris tidak sesuai header.');
                }
                $row = array_map(fn ($v) => trim($v ?? ''), array_combine($header, $values));
                foreach ($appColumns as $column) {
                    $value = $row[$column];
                    if ($value === '' || (isset($appValues[$column]) && $appValues[$column] !== $value)) {
                        $fail('Satu file CSV hanya boleh berisi satu aplikasi; periksa kolom '.$column.'.');
                    }
                    $appValues[$column] = $value;
                }
                $id = $row[$mapping['reviewId']];
                $text = $row[$mapping['Review Teks']];
                $rating = $row[$mapping['rating']];
                $date = $this->normalizeDate($row[$mapping['date']]);
                if ($id === '' || mb_strlen($id) > 100 || isset($seen[$id]) || $text === '' || mb_strlen($text) > 10000
                    || ! in_array($rating, ['1', '2', '3', '4', '5'], true) || $date === null) {
                    $fail('Baris tidak valid: periksa ID unik, teks, rating 1–5 dan tanggal YYYY-MM-DD HH:MM:SS atau ISO yang didukung.');
                }
                $seen[$id] = true;
                $rows[] = ['source_review_id' => $id, 'teks_ulasan' => $text,
                    'rating' => (int) $rating, 'tanggal_ulasan' => $date, 'sumber' => 'csv'];
                if (count($rows) > 10000) {
                    $fail('Maksimum 10.000 ulasan per unggahan.');
                }
            }
            if (! $rows) {
                $fail('CSV tidak berisi ulasan.');
            }
            return [
                'rows' => $rows,
                'metadata' => $appValues,
            ];
        } finally {
            fclose($stream);
        }
    }
}
