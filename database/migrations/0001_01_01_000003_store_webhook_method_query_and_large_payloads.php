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
            $table->longText('query')->nullable()->after('method');
            $table->longText('payload')->change();
        });
    }

    public function down(): void
    {
        Schema::table(Config::tablePrefix().'_webhooks', function (Blueprint $table): void {
            $table->text('payload')->change();
            $table->dropColumn(['method', 'query']);
        });
    }
};
