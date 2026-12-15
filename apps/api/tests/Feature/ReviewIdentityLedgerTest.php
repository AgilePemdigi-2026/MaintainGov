<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Services\ReviewIdentityLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReviewIdentityLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): Pengguna
    {
        return Pengguna::create(['nama'=>'Identity test', 'email'=>uniqid().'@test.local',
            'password'=>'password123', 'role'=>'Tim Maintenance']);
    }

    private function upload(array $rows, ?string $app = 'tangerang-live'): int
    {
        $csv = "reviewId,Review Teks,rating,date\n".implode("\n", $rows)."\n";
        $payload = ['file'=>UploadedFile::fake()->createWithContent('review.csv', $csv)];
        if ($app !== null) $payload['app_key'] = $app;
        return (int) $this->post('/api/v1/analysis-batches', $payload, ['Accept'=>'application/json'])
            ->assertStatus(202)->json('data.batch_id');
    }

    private function version(int $batch, string $id): object
    {
        return DB::table('ulasan as u')->join('review_version as v','u.review_version_id','=','v.version_id')
            ->where('u.batch_id',$batch)->where('u.source_review_id',$id)
            ->select('u.review_id','v.version_id','v.identity_id')->firstOrFail();
    }

    private function row(string $id, string $text = 'Login gagal', int $rating = 1, string $date = '2026-10-19'): string
    {
        return "$id,$text,$rating,$date";
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default'=>'database']);
        $this->actingAs($this->owner());
    }

    public function test_partial_overlap_preserves_observations_but_reuses_identity_and_version(): void
    {
        $a = $this->upload([$this->row('r1'),$this->row('r2')]);
        $b = $this->upload([$this->row('r2'),$this->row('r3')]);
        $this->assertNotSame($a,$b);
        $this->assertSame($this->version($a,'r2')->identity_id,$this->version($b,'r2')->identity_id);
        $this->assertSame($this->version($a,'r2')->version_id,$this->version($b,'r2')->version_id);
        $this->assertNotSame($this->version($a,'r2')->review_id,$this->version($b,'r2')->review_id);
        $this->assertDatabaseCount('ulasan',4);
        $this->assertDatabaseCount('review_identity',3);
        $this->assertDatabaseCount('review_version',3);
        $this->assertDatabaseCount('jobs',2);
    }

    public function test_edit_and_repeated_old_version_preserve_one_identity(): void
    {
        $a = $this->upload([$this->row('r1')]);
        $b = $this->upload([$this->row('r1','Login berhasil',5,'2026-10-20')]);
        $c = $this->upload([$this->row('r1'),$this->row('r2')]);
        $this->assertSame($this->version($a,'r1')->identity_id,$this->version($b,'r1')->identity_id);
        $this->assertNotSame($this->version($a,'r1')->version_id,$this->version($b,'r1')->version_id);
        $this->assertSame($this->version($a,'r1')->version_id,$this->version($c,'r1')->version_id);
        $this->assertDatabaseCount('review_identity',2);
        $this->assertDatabaseCount('review_version',3);
        $this->assertDatabaseCount('ulasan',4);
    }

    public function test_rating_and_date_also_define_version(): void
    {
        $this->upload([$this->row('r1')]);
        $this->upload([$this->row('r1','Login gagal',2)]);
        $this->upload([$this->row('r1','Login gagal',2,'2026-10-20')]);
        $this->assertDatabaseCount('review_identity',1);
        $this->assertDatabaseCount('review_version',3);
    }

    public function test_same_source_id_in_different_apps_and_owners_stays_separate(): void
    {
        $a = $this->upload([$this->row('r1')]);
        $b = $this->upload([$this->row('r1')],'id.go.jakarta.smartcity.jaki');
        $this->actingAs($this->owner());
        $c = $this->upload([$this->row('r1')]);
        $this->assertCount(3,array_unique([$this->version($a,'r1')->identity_id,$this->version($b,'r1')->identity_id,$this->version($c,'r1')->identity_id]));
        $this->assertDatabaseCount('review_identity',3);
    }

    public function test_identical_text_does_not_merge_distinct_case_sensitive_ids(): void
    {
        $this->upload([$this->row('R1'),$this->row('r1'),$this->row('e'),$this->row('é')]);
        $this->assertDatabaseCount('review_identity',4);
        $this->assertDatabaseCount('review_version',4);
    }

    public function test_canonical_replay_does_not_add_ledger_or_job(): void
    {
        $a = $this->upload([$this->row('r1'),$this->row('r2')]);
        $b = $this->upload([$this->row('r2'),$this->row('r1')]);
        $this->assertSame($a,$b);
        $this->assertDatabaseCount('review_identity',2);
        $this->assertDatabaseCount('review_version',2);
        $this->assertDatabaseCount('ulasan',2);
        $this->assertDatabaseCount('jobs',1);
        $this->assertDatabaseCount('analysis_request_alias',1);
    }

    public function test_legacy_unidentified_upload_is_not_inferred_or_merged(): void
    {
        $a = $this->upload([$this->row('r1')],null);
        $this->assertNull(DB::table('ulasan')->where('batch_id',$a)->value('review_version_id'));
        $this->assertDatabaseCount('review_identity',0);
        $this->upload([$this->row('r1')]);
        $this->assertDatabaseCount('review_identity',1);
        $this->assertDatabaseCount('ulasan',2);
    }

    public function test_identity_writes_rollback_with_outer_transaction(): void
    {
        $userId = (int) auth()->user()->user_id;
        $before = DB::transactionLevel();
        DB::beginTransaction();
        try {
            DB::table('pengguna_sistem')->where('user_id',$userId)->lockForUpdate()->firstOrFail();
            ReviewIdentityLedger::attach($userId,'tangerang-live',[[
                'source_review_id'=>'rollback','teks_ulasan'=>'Login gagal','rating'=>1,
                'tanggal_ulasan'=>'2026-10-19 00:00:00','sumber'=>'csv',
            ]]);
            $this->assertDatabaseCount('review_identity',1);
            $this->assertDatabaseCount('review_version',1);
        } finally {
            DB::rollBack($before);
        }
        $this->assertDatabaseCount('review_identity',0);
        $this->assertDatabaseCount('review_version',0);
    }
}
