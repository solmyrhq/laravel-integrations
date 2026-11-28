<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Integrations\Models\Integration;
use Integrations\Support\Config;
use Integrations\Tests\TestCase;

class StoreWebhookMethodQueryAndLargePayloadsTest extends TestCase
{
    private const MYSQL_TEXT_MAX_BYTES = 65_535;

    private const MYSQL_LONGTEXT_MAX_BYTES = 4_294_967_295;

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

    public function test_the_default_payload_limit_does_not_fit_in_a_mysql_text_column(): void
    {
        $this->assertGreaterThan(self::MYSQL_TEXT_MAX_BYTES, Config::webhookMaxPayloadBytes());
        $this->assertLessThanOrEqual(self::MYSQL_LONGTEXT_MAX_BYTES, Config::webhookMaxPayloadBytes());
    }

    public function test_up_widens_the_payload_column_to_longtext_on_mysql(): void
    {
        $statements = $this->mysqlStatements(fn (Migration $migration) => $migration->up());

        $this->assertContains('alter table `integration_webhooks` modify `payload` longtext not null', $statements);
    }

    public function test_up_adds_the_query_column_as_longtext_on_mysql(): void
    {
        $statements = implode("\n", $this->mysqlStatements(fn (Migration $migration) => $migration->up()));

        $this->assertStringContainsString('`query` longtext null', $statements);
    }

    public function test_down_narrows_the_payload_column_to_text_on_mysql(): void
    {
        $statements = $this->mysqlStatements(fn (Migration $migration) => $migration->down());

        $this->assertContains('alter table `integration_webhooks` modify `payload` text not null', $statements);
    }

    /**
     * @param  callable(Migration): void  $run
     * @return list<string>
     */
    private function mysqlStatements(callable $run): array
    {
        $migration = $this->migration();
        $default = config('database.default');
        config(['database.default' => 'mysql']);

        try {
            $queries = DB::connection('mysql')->pretend(fn () => $run($migration));
        } finally {
            config(['database.default' => $default]);
        }

        return array_values(array_map(static fn (array $query): string => $query['query'], $queries));
    }

    private function migration(): Migration
    {
        $migration = require __DIR__.'/../../../database/migrations/0001_01_01_000003_store_webhook_method_query_and_large_payloads.php';
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }
}
