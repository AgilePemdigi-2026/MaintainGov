<?php

namespace Tests\Feature;

use App\Services\FeedbackCsv;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FeedbackCsvRevisionTest extends TestCase
{
    private function parse(string $csv): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mg-csv-');
        try {
            file_put_contents($path, $csv);
            return (new FeedbackCsv)->parse($path);
        } finally {
            unlink($path);
        }
    }

    public function test_legacy_and_alternate_headers_map_identically(): void
    {
        $old = $this->parse("reviewId,Review Teks,rating,date\na,login gagal,1,2026-10-19 08:00:00\n");
        $new = $this->parse("review_id,content,score,at,app_name\na,login gagal,1,2026-10-19T08:00:00,JAKI\n");
        $this->assertSame($old, $new);
    }

    public function test_date_formats_and_quoted_content(): void
    {
        $rows = $this->parse("id,comment,stars,created_at\na,\"gagal, login\",1,2026-10-19\nb,login,2,2026-10-19T08:00:00+07:00\n");
        $this->assertSame('gagal, login', $rows[0]['teks_ulasan']);
        $this->assertSame('2026-10-19 00:00:00', $rows[0]['tanggal_ulasan']);
        $this->assertSame('2026-10-19 01:00:00', $rows[1]['tanggal_ulasan']);
    }

    public function test_ambiguous_aliases_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->parse("id,text,content,rating,date\na,login,crash,1,2026-10-19\n");
    }

    public function test_multiple_apps_rejected_when_metadata_present(): void
    {
        $this->expectException(ValidationException::class);
        $this->parse("id,text,rating,date,app_name\na,login,1,2026-10-19,JAKI\nb,login,1,2026-10-19,Sapawarga\n");
    }

    public function test_duplicate_source_ids_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->parse("id,text,rating,date\na,login,1,2026-10-19\na,crash,1,2026-10-19\n");
    }

    public function test_invalid_dates_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->parse("id,text,rating,date\na,login,1,2026-02-30\n");
    }
}
