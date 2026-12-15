<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ApplicationIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
        ]);

        $this->actingAs($this->user());
    }

    private function user(): Pengguna
    {
        return Pengguna::create([
            'nama' => 'Penguji Identity',
            'email' => uniqid().'@test.local',
            'password' => 'password123',
            'role' => 'Tim Maintenance',
        ]);
    }

    private function content(
        bool $reverse = false,
        bool $alternate = false
    ): string {
        $header = $alternate
            ? 'review_id,content,score,at'
            : 'reviewId,Review Teks,rating,date';

        $rows = [
            'r-1,Tidak bisa login,1,2026-11-01 10:00:00',
            'r-2,Aplikasi lambat,2,2026-11-02 10:00:00',
        ];

        if ($reverse) {
            $rows = array_reverse($rows);
        }

        return $header."\n".implode("\n", $rows)."\n";
    }

    private function upload(
        string $content,
        ?string $app = null,
        ?string $key = null
    ) {
        $payload = [
            'file' => UploadedFile::fake()
                ->createWithContent(
                    'reviews.csv',
                    $content
                ),
        ];

        if ($app !== null) {
            $payload['app_key'] = $app;
        }

        $headers = [
            'Accept' => 'application/json',
        ];

        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        return $this->post(
            '/api/v1/analysis-batches',
            $payload,
            $headers
        );
    }

    public function test_reordered_csv_reuses_batch(): void
    {
        $first = $this->upload(
            $this->content(),
            'jaki',
            'first-key'
        )->assertStatus(202);

        $this->upload(
            $this->content(true, true),
            'jaki',
            'second-key'
        )->assertStatus(202)
            ->assertJsonPath(
                'data.batch_id',
                $first->json('data.batch_id')
            );

        $this->assertDatabaseCount('analysis_batch', 1);
        $this->assertDatabaseCount('ulasan', 2);
        $this->assertDatabaseCount('jobs', 1);

        $this->assertDatabaseHas(
            'analysis_request_alias',
            ['request_key' => 'second-key']
        );
    }

    public function test_different_apps_have_separate_batches(): void
    {
        $first = $this->upload(
            $this->content(),
            'jaki'
        )->assertStatus(202);

        $second = $this->upload(
            $this->content(),
            'sapawarga'
        )->assertStatus(202);

        $this->assertNotSame(
            $first->json('data.batch_id'),
            $second->json('data.batch_id')
        );

        $this->assertDatabaseCount('analysis_batch', 2);
        $this->assertDatabaseCount('ulasan', 4);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_application_can_be_read_from_csv(): void
    {
        $content = "reviewId,Review Teks,rating,date,app_id\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,jaki\n";

        $this->upload($content)
            ->assertStatus(202)
            ->assertJsonPath('data.app_key', 'jaki');

        $this->assertDatabaseHas(
            'analysis_batch',
            ['app_key' => 'jaki']
        );
    }

    public function test_conflicting_application_is_rejected(): void
    {
        $content = "reviewId,Review Teks,rating,date,app_id\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,jaki\n";

        $this->upload($content, 'sapawarga')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('app_key');

        $this->assertDatabaseCount('analysis_batch', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_alias_cannot_be_reused_for_changed_payload(): void
    {
        $this->upload(
            $this->content(),
            'jaki',
            'original-key'
        )->assertStatus(202);

        $this->upload(
            $this->content(true),
            'jaki',
            'alias-key'
        )->assertStatus(202);

        $changed = str_replace(
            'Aplikasi lambat',
            'Aplikasi berhenti',
            $this->content()
        );

        $this->upload(
            $changed,
            'jaki',
            'alias-key'
        )->assertStatus(409);

        $this->assertDatabaseCount('analysis_batch', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_same_key_different_application_is_conflict(): void
    {
        $this->upload(
            $this->content(),
            'jaki',
            'same-key'
        )->assertStatus(202);

        $this->upload(
            $this->content(),
            'sapawarga',
            'same-key'
        )->assertStatus(409);

        $this->assertDatabaseCount('analysis_batch', 1);
    }

    public function test_legacy_upload_remains_supported(): void
    {
        $first = $this->upload(
            $this->content()
        )->assertStatus(202)
            ->assertJsonPath('data.app_key', null);

        $this->upload($this->content())
            ->assertStatus(202)
            ->assertJsonPath(
                'data.batch_id',
                $first->json('data.batch_id')
            );

        $this->assertDatabaseCount('analysis_batch', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_deduplication_is_scoped_to_owner(): void
    {
        $first = $this->upload(
            $this->content(),
            'jaki',
            'shared-key'
        )->assertStatus(202);

        $this->actingAs($this->user());

        $second = $this->upload(
            $this->content(),
            'jaki',
            'shared-key'
        )->assertStatus(202);

        $this->assertNotSame(
            $first->json('data.batch_id'),
            $second->json('data.batch_id')
        );

        $this->getJson(
            '/api/v1/analysis-batches/'
            .$first->json('data.batch_id')
        )->assertNotFound();

        $this->assertDatabaseCount('analysis_batch', 2);
    }

    public function test_changed_review_creates_new_batch(): void
    {
        $this->upload(
            $this->content(),
            'jaki'
        )->assertStatus(202);

        $changed = str_replace(
            'Aplikasi lambat',
            'Aplikasi berhenti',
            $this->content()
        );

        $this->upload(
            $changed,
            'jaki'
        )->assertStatus(202);

        $this->assertDatabaseCount('analysis_batch', 2);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_two_normalized_metadata_identifiers_can_agree(): void
    {
        $content = "reviewId,Review Teks,rating,date,app_id,package_name\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,ID.GO.JAKARTA.SMARTCITY.JAKI,id.go.jakarta.smartcity.jaki\n";

        $this->upload($content, 'id.go.jakarta.smartcity.jaki')
            ->assertStatus(202)
            ->assertJsonPath('data.app_key', 'id.go.jakarta.smartcity.jaki');
        $this->assertDatabaseCount('analysis_batch', 1);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_conflicting_metadata_columns_are_rejected_with_or_without_selector(): void
    {
        $content = "reviewId,Review Teks,rating,date,app_id,package_name\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,id.go.jakarta.smartcity.jaki,com.sapawarga.jds\n";

        foreach ([null, 'id.go.jakarta.smartcity.jaki', 'com.sapawarga.jds'] as $app) {
            $this->upload($content, $app)
                ->assertUnprocessable()->assertJsonValidationErrors('app_key');
        }
        $this->assertDatabaseCount('analysis_batch', 0);
        $this->assertDatabaseCount('ulasan', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_invalid_second_metadata_identifier_is_not_silently_ignored(): void
    {
        $content = "reviewId,Review Teks,rating,date,app_id,package_name\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,jaki,invalid app!\n";

        $this->upload($content, 'jaki')
            ->assertUnprocessable()->assertJsonValidationErrors('app_key');
        $this->assertDatabaseCount('analysis_batch', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_package_name_alone_is_an_identity_but_app_name_is_not(): void
    {
        $content = "reviewId,Review Teks,rating,date,package_name\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,com.sapawarga.jds\n";
        $this->upload($content)
            ->assertStatus(202)->assertJsonPath('data.app_key', 'com.sapawarga.jds');

        $display = "reviewId,Review Teks,rating,date,app_name\n"
            ."r-1,Tidak bisa login,1,2026-11-01 10:00:00,Sapawarga\n";
        $this->upload($display)
            ->assertStatus(202)->assertJsonPath('data.app_key', null);
        $this->assertDatabaseCount('analysis_batch', 2);
        $this->assertDatabaseCount('jobs', 2);
    }

    public function test_case_distinct_source_ids_survive_canonical_replay(): void
    {
        $header = "reviewId,Review Teks,rating,date\n";
        $upper = "R-1,Tidak bisa login,1,2026-11-01 10:00:00\n";
        $lower = "r-1,Aplikasi lambat,2,2026-11-01 10:00:00\n";

        $first = $this->upload($header.$upper.$lower, 'tangerang-live', 'case-first')
            ->assertStatus(202);
        $id = $first->json('data.batch_id');

        $originalIds = DB::table('ulasan')->where('batch_id', $id)
            ->orderBy('review_id')->pluck('review_id')->all();

        for ($i = 0; $i < 2; $i++) {
            $this->upload($header.$lower.$upper, 'tangerang-live', 'case-replay')
                ->assertStatus(202)->assertJsonPath('data.batch_id', $id);
        }

        $this->assertSame(
            ['R-1', 'r-1'],
            DB::table('ulasan')->where('batch_id', $id)
                ->orderBy('review_id')->pluck('source_review_id')->all()
        );
        $this->assertSame(
            $originalIds,
            DB::table('ulasan')->where('batch_id', $id)
                ->orderBy('review_id')->pluck('review_id')->all()
        );
        $this->assertDatabaseCount('analysis_batch', 1);
        $this->assertDatabaseCount('analysis_request_alias', 1);
        $this->assertDatabaseCount('ulasan', 2);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_same_database_queue_rolls_back_with_batch_and_reviews(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => DB::getDefaultConnection(),
            'queue.connections.database.after_commit' => true,
        ]);

        DB::beginTransaction();
        try {
            $this->upload($this->content(), 'jaki')
                ->assertStatus(202)->assertJsonPath('data.status', 'Diproses');
            $this->assertDatabaseCount('analysis_batch', 1);
            $this->assertDatabaseCount('ulasan', 2);
            $this->assertDatabaseCount('jobs', 1);
        } finally {
            DB::rollBack();
        }

        $this->assertDatabaseCount('analysis_batch', 0);
        $this->assertDatabaseCount('ulasan', 0);
        $this->assertDatabaseCount('jobs', 0);
    }
}
