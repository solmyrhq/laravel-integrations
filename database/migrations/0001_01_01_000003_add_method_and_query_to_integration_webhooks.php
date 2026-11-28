<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Integrations\Support\Config;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Config::tablePrefix().'_webhooks', function (Blueprint $table): void {
            $table->string('method', 16)->default('POST')->after('event_type');
            $table->text('query')->nullable()->after('method');
        });
    }

    public function down(): void
    {
        Schema::table(Config::tablePrefix().'_webhooks', function (Blueprint $table): void {
            $table->dropColumn(['method', 'query']);
        });
    }
};
