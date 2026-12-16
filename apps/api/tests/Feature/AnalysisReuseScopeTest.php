<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AnalysisReuseScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_scope_is_partitioned_by_persisted_owner_and_application(): void
    {
        config(['queue.default' => 'sync', 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $scopes = [];
        Http::fake(function ($request) use (&$scopes) {
            $scopes[] = $request->header('X-MG-Inference-Scope')[0] ?? null;
            return Http::response(['schema_version' => '1.0', 'analysis_version' => 'reuse-test',
                'batch_id' => $request['batch_id'], 'results' => [[
                    'review_id' => $request['reviews'][0]['review_id'], 'kategori' => 'other', 'sentimen' => 'neutral',
                ]], 'cases' => []]);
        });
        $a = Pengguna::create(['nama' => 'A', 'email' => 'scope-a@test.local', 'password' => 'password123', 'role' => 'Tim Maintenance']);
        $b = Pengguna::create(['nama' => 'B', 'email' => 'scope-b@test.local', 'password' => 'password123', 'role' => 'Tim Maintenance']);
        foreach ([[$a, 'app-a'], [$a, 'app-a'], [$a, 'app-b'], [$b, 'app-a'], [$a, null]] as $i => [$user, $app]) {
            $file = UploadedFile::fake()->createWithContent('reviews.csv', "reviewId,Review Teks,rating,date\nr-$i,gagal login,1,2026-10-19 08:00:00\n");
            $data = ['file' => $file];
            if ($app !== null) $data['app_key'] = $app;
            $this->actingAs($user)->post('/api/v1/analysis-batches', $data, [
                'Accept' => 'application/json', 'X-MG-Inference-Scope' => str_repeat('f', 64),
            ])->assertStatus(202)->assertJsonPath('data.status', 'Selesai');
        }
        $this->assertCount(5, $scopes);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $scopes[0]);
        $this->assertSame($scopes[0], $scopes[1]);
        $this->assertCount(3, array_unique([$scopes[0], $scopes[2], $scopes[3]]));
        $this->assertNotSame(str_repeat('f', 64), $scopes[0]);
        $this->assertNull($scopes[4]);
    }
}
