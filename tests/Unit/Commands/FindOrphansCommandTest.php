<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Integrations\Models\Integration;
use Integrations\Tests\Fixtures\AbstractTestModel;
use Integrations\Tests\Fixtures\UntimestampedTestModel;
use Integrations\Tests\TestCase;

class FindOrphansCommandTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test']);
    }

    public function test_it_reports_a_row_with_no_mapping(): void
    {
        $mapped = Integration::create(['provider' => 'a', 'name' => 'Mapped']);
        $this->integration->mapExternalId('EXT-1', $mapped);

        $orphan = Integration::create(['provider' => 'b', 'name' => 'Orphan']);

        $this->artisan('integrations:find-orphans', ['model' => Integration::class])
            ->assertSuccessful()
            ->expectsOutputToContain((string) $orphan->id)
            ->expectsOutputToContain('row(s) with no external ID');
    }

    public function test_it_reports_nothing_when_every_row_is_mapped(): void
    {
        // The integration doing the mapping needs one too, or it counts itself.
        $this->integration->mapExternalId('EXT-SELF', $this->integration);

        $mapped = Integration::create(['provider' => 'a', 'name' => 'Mapped']);
        $this->integration->mapExternalId('EXT-1', $mapped);

        $this->artisan('integrations:find-orphans', ['model' => Integration::class])
            ->assertSuccessful()
            ->expectsOutputToContain('every one has a mapping');
    }

    public function test_it_scopes_to_one_integration(): void
    {
        $other = Integration::create(['provider' => 'other', 'name' => 'Other']);

        $mapped = Integration::create(['provider' => 'a', 'name' => 'Mapped elsewhere']);
        $other->mapExternalId('EXT-1', $mapped);

        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--integration' => (string) $this->integration->id,
        ])
            ->assertSuccessful()
            ->expectsOutputToContain((string) $mapped->id);
    }

    public function test_it_caps_output_at_the_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            Integration::create(['provider' => 'orphan', 'name' => "Orphan {$i}"]);
        }

        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--limit' => '2',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('2 row(s) with no external ID');
    }

    public function test_it_reads_only_the_columns_it_prints(): void
    {
        // A mapped model can store payloads inline (file contents, raw API
        // responses). Selecting `*` loads every byte of every chunk to print an
        // id and a date, which exhausts memory on exactly the model most likely
        // to need this command. Integration stands in here: its credentials and
        // metadata columns must not appear in the scan.
        Integration::create(['provider' => 'orphan', 'name' => 'Orphan']);

        $scans = [];
        DB::listen(function (QueryExecuted $query) use (&$scans): void {
            if (str_contains($query->sql, 'from "integrations"')) {
                $scans[] = $query->sql;
            }
        });

        $this->artisan('integrations:find-orphans', ['model' => Integration::class])->assertSuccessful();

        $this->assertNotEmpty($scans, 'expected the model scan to run');

        foreach ($scans as $sql) {
            $this->assertStringNotContainsString('select *', $sql, "scanned whole rows: {$sql}");
            $this->assertStringNotContainsString('credentials', $sql, "pulled a payload column: {$sql}");
        }
    }

    public function test_it_finds_an_orphan_beyond_the_first_chunk(): void
    {
        $this->insertIntegrations(1001);

        $ids = Integration::query()->orderBy('id')->pluck('id');
        $orphanId = $ids->pop();

        foreach ($ids->chunk(200) as $chunk) {
            DB::table('integration_mappings')->insert($chunk->map(fn (int $id): array => [
                'integration_id' => $this->integration->id,
                'external_id' => "EXT-{$id}",
                'internal_type' => Integration::class,
                'internal_id' => (string) $id,
            ])->all());
        }

        $scans = $this->recordModelScans();

        $this->artisan('integrations:find-orphans', ['model' => Integration::class])
            ->assertSuccessful()
            ->expectsTable(['ID', 'Created'], [[(string) $orphanId, '2026-01-02 03:04:05']]);

        $this->assertSame(2, $scans->count());
    }

    public function test_it_reads_no_further_chunk_once_it_has_enough_orphans(): void
    {
        $this->insertIntegrations(1001);

        $scans = $this->recordModelScans();

        $this->artisan('integrations:find-orphans', ['model' => Integration::class, '--limit' => '1000'])
            ->assertSuccessful()
            ->expectsOutputToContain('1000 row(s) with no external ID');

        $this->assertSame(1, $scans->count());
    }

    public function test_it_prints_a_dash_for_a_row_with_no_creation_time(): void
    {
        DB::table('integrations')->update(['created_at' => null]);

        $this->artisan('integrations:find-orphans', ['model' => Integration::class])
            ->assertSuccessful()
            ->expectsTable(['ID', 'Created'], [[(string) $this->integration->id, '-']]);
    }

    public function test_it_prints_a_dash_for_a_model_without_timestamps(): void
    {
        $this->artisan('integrations:find-orphans', ['model' => UntimestampedTestModel::class])
            ->assertSuccessful()
            ->expectsTable(['ID', 'Created'], [[(string) $this->integration->id, '-']]);
    }

    public function test_it_says_so_when_it_stopped_at_the_limit(): void
    {
        // A silent cap reads as a complete answer: "2 row(s)" when there are
        // five sends someone away thinking they've seen the whole problem.
        for ($i = 0; $i < 5; $i++) {
            Integration::create(['provider' => 'orphan', 'name' => "Orphan {$i}"]);
        }

        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--limit' => '2',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('2 row(s) with no external ID')
            ->expectsOutputToContain('Stopped at the --limit of 2');
    }

    public function test_it_stays_quiet_about_the_limit_when_it_found_everything(): void
    {
        Integration::create(['provider' => 'orphan', 'name' => 'Orphan']);

        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--limit' => '50',
        ])
            ->assertSuccessful()
            ->doesntExpectOutputToContain('Stopped at the --limit');
    }

    public function test_it_rejects_a_class_that_is_not_a_model(): void
    {
        $this->artisan('integrations:find-orphans', ['model' => 'App\\Nope'])
            ->assertFailed()
            ->expectsOutputToContain('fully-qualified Eloquent model class');
    }

    public function test_it_rejects_an_abstract_model_class(): void
    {
        $this->artisan('integrations:find-orphans', ['model' => AbstractTestModel::class])
            ->assertFailed()
            ->expectsOutputToContain('is abstract');
    }

    public function test_it_rejects_an_unknown_integration_id(): void
    {
        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--integration' => '999999',
        ])
            ->assertFailed()
            ->expectsOutputToContain('No integration with id 999999');
    }

    public function test_it_rejects_a_non_numeric_limit(): void
    {
        $this->artisan('integrations:find-orphans', [
            'model' => Integration::class,
            '--limit' => 'lots',
        ])
            ->assertFailed()
            ->expectsOutputToContain('--limit option must be a positive integer');
    }

    private function insertIntegrations(int $count): void
    {
        foreach (array_chunk(range(1, $count), 200) as $chunk) {
            DB::table('integrations')->insert(array_map(static fn (int $i): array => [
                'provider' => 'bulk',
                'name' => "Bulk {$i}",
                'created_at' => '2026-01-02 03:04:05',
            ], $chunk));
        }
    }

    /**
     * @return Collection<int, string>
     */
    private function recordModelScans(): Collection
    {
        $scans = new Collection;

        DB::listen(function (QueryExecuted $query) use ($scans): void {
            if (str_contains($query->sql, 'from "integrations"')) {
                $scans->push($query->sql);
            }
        });

        return $scans;
    }
}
