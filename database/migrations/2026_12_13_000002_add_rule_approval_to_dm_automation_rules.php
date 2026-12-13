<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dm_automation_rules')) {
            return;
        }

        Schema::table('dm_automation_rules', function (Blueprint $table): void {
            if (! Schema::hasColumn('dm_automation_rules', 'approval_mode')) {
                $table->string('approval_mode', 32)->default('per_dm')->after('require_human_approval');
            }

            if (! Schema::hasColumn('dm_automation_rules', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approval_mode');
            }

            if (! Schema::hasColumn('dm_automation_rules', 'approved_by_user_id')) {
                $table->uuid('approved_by_user_id')->nullable()->after('approved_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('dm_automation_rules')) {
            return;
        }

        Schema::table('dm_automation_rules', function (Blueprint $table): void {
            foreach (['approved_by_user_id', 'approved_at', 'approval_mode'] as $column) {
                if (Schema::hasColumn('dm_automation_rules', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
