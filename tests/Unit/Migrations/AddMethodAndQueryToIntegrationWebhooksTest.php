<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Integrations\Models\Integration;
use Integrations\Tests\TestCase;

class AddMethodAndQueryToIntegrationWebhooksTest extends TestCase
{
    public function test_down_drops_the_method_and_query_columns(): void
    {
        $migration = $this->migration();
        $migration->down();

        $this->assertFalse(Schema::hasColumn('integration_webhooks', 'method'));
        $this->assertFalse(Schema::hasColumn('integration_webhooks', 'query'));

        $migration->up();
    }

    public function test_up_gives_existing_rows_post_and_no_query(): void
    {
        $migration = $this->migration();
        $migration->down();
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);
        DB::table('integration_webhooks')->insert([
            'integration_id' => $integration->id,
            'delivery_id' => 'before-upgrade',
            'payload' => '{}',
            'headers' => '{}',
            'status' => 'processed',
        ]);

        $migration->up();

        $row = DB::table('integration_webhooks')->where('delivery_id', 'before-upgrade')->sole();
        $this->assertSame('POST', $row->method);
        $this->assertNull($row->query);
    }

    private function migration(): Migration
    {
        $migration = require __DIR__.'/../../../database/migrations/0001_01_01_000003_add_method_and_query_to_integration_webhooks.php';
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
