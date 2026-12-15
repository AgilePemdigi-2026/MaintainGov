<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Services\ReviewIdentityLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MaintenanceCaseMatchingTest extends TestCase
{
    use RefreshDatabase;

    private Pengguna $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->user();
        $this->actingAs($this->owner);
    }

    private function user(): Pengguna
    {
        return Pengguna::create(['nama'=>'Matching test','email'=>uniqid().'@test.local','password'=>'password123','role'=>'Tim Maintenance']);
    }

    private function makeCase(array $ids, string $app = 'tangerang-live', ?int $owner = null, string $rule = 'login_failure', string $version = 'test-v1', string $text = 'OTP tidak masuk', array $dates = []): int
    {
        $owner ??= (int) $this->owner->user_id;
        return DB::transaction(function () use ($ids, $app, $owner, $rule, $version, $text, $dates) {
            DB::table('pengguna_sistem')->where('user_id', $owner)->lockForUpdate()->firstOrFail();
            $batch = DB::table('analysis_batch')->insertGetId(['user_id'=>$owner,'nama_file'=>'fixture.csv','jumlah_data'=>count($ids),'status_analisis'=>'Selesai','app_key'=>$app,'analysis_version'=>$version,'created_at'=>now()], 'batch_id');
            $case = DB::table('maintenance_case')->insertGetId(['batch_id'=>$batch,'group_key'=>$rule.':cluster_0000','judul_issue'=>'Fixture','kategori'=>'Bug','modul'=>'Auth','fitur'=>'Login','severity'=>'high','priority_score'=>7.3,'ringkasan_masalah'=>'Fixture','status_validasi'=>'Pending','created_at'=>now()], 'case_id');
            $rows = array_map(fn ($id) => ['source_review_id'=>$id,'teks_ulasan'=>$text,'rating'=>1,'sumber'=>'csv','tanggal_ulasan'=>$dates[$id] ?? '2026-10-19 00:00:00'], $ids);
            foreach (ReviewIdentityLedger::attach($owner,$app,$rows) as $r) {
                DB::table('ulasan')->insert(['batch_id'=>$batch,'case_id'=>$case]+$r);
            }
            return (int) $case;
        });
    }

    private function url(int $id, string $suffix = ''): string
    {
        return '/api/v1/maintenance-cases/'.$id.$suffix;
    }

    private function proposal(int $source): array
    {
        return $this->getJson($this->url($source,'/match-candidates'))->assertOk()->json('data.0');
    }

    private function link(int $source, int $target, string $token)
    {
        return $this->postJson($this->url($source,'/consolidate'), ['target_case_id'=>$target,'confirmed'=>true,'evidence_token'=>$token]);
    }

    public function test_confirmation_preserves_all_rows_and_counts_union_once(): void
    {
        $target = $this->makeCase(['r1','r2']);
        $source = $this->makeCase(['r2','r3']);
        $p = $this->proposal($source);
        $this->assertSame('SHARED_VERSION_REVIEW',$p['proposal']);
        $this->assertTrue($p['eligible_for_confirmation']);
        $this->assertSame(3,$p['union_identities']);
        $this->assertDatabaseCount('maintenance_case_link',0);
        $this->link($source,$target,$p['evidence_token'])->assertOk()->assertJsonPath('data.effective_evidence_count',3)->assertJsonPath('data.observations',4);
        $this->link($source,$target,$p['evidence_token'])->assertOk();
        $this->assertDatabaseCount('maintenance_case_link',1);
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$target,'priority_model'=>'p3-rational-v1','priority_frequency'=>3,'priority_input_severity'=>'high','priority_score'=>7.69,'analytical_priority_score'=>7.69]);
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$source,'priority_score'=>7.3,'priority_model'=>null]);
        $this->assertDatabaseCount('maintenance_case',2);
        $this->assertDatabaseCount('ulasan',4);
        $this->assertSame(2,DB::table('ulasan')->where('case_id',$source)->count());
        $this->getJson($this->url($source))->assertOk()->assertJsonPath('data.consolidation.consolidated_into_case_id',$target);
        $this->getJson($this->url($target))->assertOk()->assertJsonCount(4,'data.reviews')->assertJsonPath('data.consolidation.effective_evidence_count',3);
        $this->getJson('/api/v1/maintenance-cases')->assertOk()->assertJsonPath('meta.total',1);
        $this->postJson($this->url($source,'/validate'),['keputusan'=>'Ya'])->assertConflict();
        $this->postJson($this->url($target,'/validate'),['keputusan'=>'Ya'])->assertOk();
        $this->assertDatabaseCount('maintenance_backlog',1);
    }

    public function test_cross_scope_and_different_model_are_rejected(): void
    {
        $target = $this->makeCase(['r1']);
        foreach ([$this->makeCase(['r1'],'com.sapawarga.jds'), $this->makeCase(['r1'],'tangerang-live',null,'login_failure','test-v2')] as $source) {
            $this->getJson($this->url($source,'/match-candidates'))->assertOk()->assertJsonCount(0,'data');
            $this->link($source,$target,str_repeat('a',64))->assertConflict();
        }
        $other = $this->makeCase(['r1'],'tangerang-live',(int) $this->user()->user_id);
        $this->getJson($this->url($other,'/match-candidates'))->assertForbidden();
        $this->link($other,$target,str_repeat('a',64))->assertForbidden();
        $this->assertDatabaseCount('maintenance_case_link',0);
    }

    public function test_edited_identity_and_metadata_conflict_are_review_only(): void
    {
        $this->makeCase(['r1']);
        $edited = $this->makeCase(['r1'],'tangerang-live',null,'login_failure','test-v1','Password gagal');
        $p = $this->proposal($edited);
        $this->assertSame('EDITED_IDENTITY_REVIEW',$p['proposal']);
        $this->assertFalse($p['eligible_for_confirmation']);
        $this->link($edited,$p['target_case_id'],$p['evidence_token'])->assertConflict();
        $different = $this->makeCase(['r1'],'tangerang-live',null,'slow_application');
        $p = $this->proposal($different);
        $this->assertSame('INCOMPATIBLE_METADATA_REVIEW',$p['proposal']);
        $this->assertFalse($p['eligible_for_confirmation']);
        $this->assertDatabaseCount('maintenance_case_link',0);
    }

    public function test_resolved_replay_and_possible_recurrence_do_not_reopen_backlog(): void
    {
        $target = $this->makeCase(['r1']);
        $this->postJson($this->url($target,'/validate'),['keputusan'=>'Ya'])->assertOk();
        DB::table('maintenance_backlog')->where('case_id',$target)->update(['status'=>'Selesai']);
        $replay = $this->makeCase(['r1']);
        $p = $this->proposal($replay);
        $this->assertSame('RESOLVED_HISTORY_REVIEW_NO_NEW_IDENTITY',$p['lifecycle']);
        $this->link($replay,$target,$p['evidence_token'])->assertConflict();
        $this->getJson($this->url($replay,'/consolidation'))->assertOk()->assertJsonPath('data.historical_replay_of_case_id',$target);
        $this->postJson($this->url($replay,'/validate'),['keputusan'=>'Ya'])->assertConflict();
        $this->assertDatabaseMissing('maintenance_backlog',['case_id'=>$replay]);
        $this->postJson($this->url($replay,'/validate'),['keputusan'=>'Tidak'])->assertOk();
        $new = $this->makeCase(['r1','r2']);
        $p = collect($this->getJson($this->url($new,'/match-candidates'))->assertOk()->json('data'))->firstWhere('target_case_id',$target);
        $this->assertSame('POSSIBLE_RECURRENCE_REVIEW',$p['lifecycle']);
        $this->assertFalse($p['eligible_for_confirmation']);
        $this->assertDatabaseHas('maintenance_backlog',['case_id'=>$target,'status'=>'Selesai']);
        $this->assertDatabaseCount('maintenance_case_link',0);
    }

    public function test_stale_evidence_and_chain_are_blocked(): void
    {
        $a=$this->makeCase(['r1']); $b=$this->makeCase(['r1','r2']); $c=$this->makeCase(['r1','r3']);
        $old=collect($this->getJson($this->url($c,'/match-candidates'))->assertOk()->json('data'))->firstWhere('target_case_id',$a);
        $p=$this->proposal($b);
        $this->link($b,$a,$p['evidence_token'])->assertOk();
        $this->link($c,$a,$old['evidence_token'])->assertConflict();
        $this->link($c,$b,str_repeat('a',64))->assertConflict();
        $p=$this->proposal($c);
        $this->assertSame($a,$p['target_case_id']);
        $this->link($c,$a,$p['evidence_token'])->assertOk()->assertJsonPath('data.effective_evidence_count',3);
        $this->assertDatabaseCount('maintenance_case_link',2);
    }

    public function test_distinct_ids_with_identical_text_do_not_create_overlap_candidate(): void
    {
        $this->makeCase(['r1']); $source=$this->makeCase(['r2']);
        $this->getJson($this->url($source,'/match-candidates'))->assertOk()->assertJsonCount(0,'data');
    }

    public function test_recurrence_requires_dated_novel_evidence_and_preserves_old_backlog(): void
    {
        $target = $this->makeCase(['r1']);
        $this->postJson($this->url($target,'/validate'), ['keputusan'=>'Ya'])->assertOk();
        $reference = now()->subDays(2)->format('Y-m-d H:i:s');
        DB::table('maintenance_backlog')->where('case_id',$target)->update(['status'=>'Selesai','updated_at'=>$reference]);
        DB::table('review_identity')->where('source_review_id','r1')->update(['first_observed_at'=>now()->subDays(3)]);
        $old = DB::table('maintenance_backlog')->where('case_id',$target)->first();
        $replay = $this->makeCase(['r1']);
        $this->assertFalse($this->proposal($replay)['eligible_for_recurrence']);
        $undated = $this->makeCase(['r1','old']);
        $p = collect($this->getJson($this->url($undated,'/match-candidates'))->assertOk()->json('data'))->firstWhere('target_case_id',$target);
        $this->assertFalse($p['eligible_for_recurrence']);
        $this->postJson($this->url($undated,'/recurrence'), ['target_case_id'=>$target,'confirmed'=>true,'evidence_token'=>$p['evidence_token']])->assertConflict();
        $source = $this->makeCase(['r1','new'], dates: ['new'=>now()->subDay()->format('Y-m-d H:i:s')]);
        $p = collect($this->getJson($this->url($source,'/match-candidates'))->assertOk()->json('data'))->firstWhere('target_case_id',$target);
        $this->assertTrue($p['eligible_for_recurrence']);
        $this->assertSame(1,$p['post_reference_evidence_count']);
        $payload=['target_case_id'=>$target,'confirmed'=>true,'evidence_token'=>$p['evidence_token']];
        $this->postJson($this->url($source,'/recurrence'), array_replace($payload,['evidence_token'=>str_repeat('a',64)]))->assertConflict();
        $this->postJson($this->url($source,'/recurrence'), $payload)->assertOk()->assertJsonPath('data.recurrence.target_case_id',$target);
        $this->postJson($this->url($source,'/recurrence'), $payload)->assertOk();
        $this->assertDatabaseCount('maintenance_case_recurrence',1);
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$source,'priority_model'=>'p3-rational-recurrence-v1','priority_frequency'=>1,'priority_score'=>7.27,'analytical_priority_score'=>7.27]);
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$target,'priority_score'=>7.3,'priority_model'=>null]);
        $this->assertDatabaseCount('maintenance_case_link',0);
        $this->assertDatabaseCount('maintenance_backlog',1);
        $this->assertEquals($old,DB::table('maintenance_backlog')->where('case_id',$target)->first());
        $this->getJson($this->url($source,'/consolidation'))->assertOk()->assertJsonPath('data.recurrence.new_evidence_count',1);
        $this->postJson($this->url($source,'/validate'), ['keputusan'=>'Ya'])->assertOk();
        $this->assertDatabaseCount('maintenance_backlog',2);
        $this->assertEquals($old,DB::table('maintenance_backlog')->where('case_id',$target)->first());
    }

    public function test_effective_score_order_and_manual_override_preserve_analytical_baseline(): void
    {
        $a=$this->makeCase(['a']); $b=$this->makeCase(['b']);
        DB::transaction(function () use ($a,$b) {
            \App\Services\MaintenancePriority::writePending($a,'high',1);
            DB::table('maintenance_case')->where('case_id',$b)->update(['severity'=>'medium']);
            \App\Services\MaintenancePriority::writePending($b,'medium',1);
        });
        $this->getJson('/api/v1/maintenance-cases')->assertOk()->assertJsonPath('data.0.case_id',$a);
        $ba=$this->postJson($this->url($a,'/validate'),['keputusan'=>'Ya'])->assertOk()->json('data.backlog_id');
        $bb=$this->postJson($this->url($b,'/validate'),['keputusan'=>'Ya'])->assertOk()->json('data.backlog_id');
        $url='/api/v1/maintenance-backlog/'.$bb;
        $this->patchJson($url,['ringkasan_masalah'=>'Edited','priority_score'=>4.94])->assertOk();
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$b,'priority_override_at'=>null]);
        $this->patchJson($url,['ringkasan_masalah'=>'Edited','priority_score'=>9.25])->assertOk()->assertJsonPath('data.case.case_id',$b);
        $row=DB::table('maintenance_case')->where('case_id',$b)->first();
        $this->assertSame(9.25,(float)$row->priority_score);
        $this->assertSame(4.94,(float)$row->analytical_priority_score);
        $this->assertSame(4.94,(float)$row->priority_override_previous_score);
        $this->assertSame((int)$this->owner->user_id,(int)$row->priority_override_by);
        $this->assertNotNull($row->priority_override_at);
        $this->assertSame('medium',$row->priority_input_severity);
        $this->getJson('/api/v1/maintenance-backlog')->assertOk()->assertJsonPath('data.0.case_id',$b);
        $this->getJson('/api/v1/maintenance-cases?status=Valid')->assertOk()->assertJsonPath('data.0.case_id',$b);
        $this->patchJson($url,['ringkasan_masalah'=>'Edited again','priority_score'=>9.25])->assertOk();
        $this->assertEquals($row->priority_override_at,DB::table('maintenance_case')->where('case_id',$b)->value('priority_override_at'));
        DB::table('maintenance_backlog')->where('backlog_id',$bb)->update(['status'=>'Selesai']);
        $this->patchJson($url,['ringkasan_masalah'=>'Forbidden','priority_score'=>1])->assertConflict();
        $this->assertDatabaseHas('maintenance_case',['case_id'=>$b,'priority_score'=>9.25,'analytical_priority_score'=>4.94]);
    }

    public function test_recurrence_cross_owner_forbidden_and_replay_not_eligible(): void
    {
        $target=$this->makeCase(['r1']);
        $source=$this->makeCase(['r1'],'tangerang-live',(int) $this->user()->user_id);
        $this->postJson($this->url($source,'/recurrence'),['target_case_id'=>$target,'confirmed'=>true,'evidence_token'=>str_repeat('a',64)])->assertForbidden();
        $this->assertDatabaseCount('maintenance_case_recurrence',0);
    }
}
