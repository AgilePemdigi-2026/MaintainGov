<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Services\MaintenancePriority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MaintenancePriorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_p3_reference_values_and_monotonicity(): void
    {
        foreach ([1=>7.27, 3=>7.69, 6=>8.12, 11=>8.57, 40=>9.4, 86=>9.69] as $f=>$expected) {
            $this->assertSame($expected, MaintenancePriority::score('high', $f));
        }
        $this->assertSame(7.23, MaintenancePriority::score('medium', 59));
        $this->assertSame(2.61, MaintenancePriority::score('low', 1));
        foreach (['low','medium','high'] as $severity) {
            $previous = 0;
            foreach ([1,2,3,5,10,11,40,86,100,1000,10000] as $f) {
                $score = MaintenancePriority::score($severity, $f);
                $this->assertGreaterThanOrEqual($previous, $score);
                $this->assertLessThanOrEqual(10, $score);
                $previous = $score;
            }
        }
    }

    public function test_identified_upload_uses_database_evidence_not_wire_score_and_preserves_replay(): void
    {
        config(['queue.default'=>'sync','app.key'=>'base64:'.base64_encode(str_repeat('x',32))]);
        Http::fake(function ($request) {
            $ids = array_column($request['reviews'], 'review_id');
            return Http::response(['schema_version'=>'1.0','analysis_version'=>'priority-test','batch_id'=>$request['batch_id'],
                'results'=>array_map(fn ($id)=>['review_id'=>$id,'kategori'=>'Bug','sentimen'=>'negative'], $ids),
                'cases'=>[['group_key'=>'login_failure:cluster_0000','member_review_ids'=>$ids,'judul'=>'Login','ringkasan'=>'Fixture',
                    'category'=>'Bug','severity'=>'high','module'=>'Auth','feature'=>'Login','priority_score'=>1.0]]]);
        });
        $user=Pengguna::create(['nama'=>'Priority','email'=>'priority@test.local','password'=>'password123','role'=>'Tim Maintenance']);
        $this->actingAs($user);
        $csv="reviewId,Review Teks,rating,date\nr1,gagal login,1,2026-10-19 08:00:00\nr2,gagal login,1,2026-10-19 08:00:00\nr3,gagal login,1,2026-10-19 08:00:00\n";
        foreach (['app-a','app-a','app-b',null] as $app) {
            $data=['file'=>UploadedFile::fake()->createWithContent('reviews.csv',$csv)];
            if ($app !== null) $data['app_key']=$app;
            $this->post('/api/v1/analysis-batches',$data,['Accept'=>'application/json'])->assertStatus(202)->assertJsonPath('data.status','Selesai');
        }
        $this->assertDatabaseCount('analysis_batch',3);
        $this->assertDatabaseCount('maintenance_case',3);
        $this->assertDatabaseCount('ulasan',9);
        $this->assertDatabaseCount('review_identity',6);
        $this->assertSame(2, DB::table('maintenance_case')->where('priority_model',MaintenancePriority::MODEL)->where('priority_frequency',3)->where('priority_score',7.69)->count());
        $this->assertSame(1, DB::table('maintenance_case')->whereNull('priority_model')->where('priority_score',1)->count());
        Http::assertSentCount(3);
    }
}
