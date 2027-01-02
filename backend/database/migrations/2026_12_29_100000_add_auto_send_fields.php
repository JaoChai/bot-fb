<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ระบบส่งของแทนคน (Decision-assisted): สวิตช์รายบอท + คอลัมน์บันทึกผลตัดสินต่องาน
// auto_send_mode: off (ให้คนกดเหมือนเดิม) | shadow (ซ้อมบันทึกผล ไม่ส่ง) | on (ส่งเอง)
// คอลัมน์ auto_send_* บน account_deliveries เป็นผลตัดสินล่าสุดของงานนั้น (audit) — nullable ทั้งหมดยังไม่ผูกกับอะไร
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bots', function (Blueprint $table) {
            $table->string('auto_send_mode', 20)->default('off')->after('auto_delivery_enabled');
        });

        Schema::table('account_deliveries', function (Blueprint $table) {
            $table->string('auto_send_decision', 24)->nullable()->after('chosen_set_size');
            $table->string('auto_send_reason', 64)->nullable()->after('auto_send_decision');
            $table->json('auto_send_scores')->nullable()->after('auto_send_reason');
            $table->string('auto_send_model', 120)->nullable()->after('auto_send_scores');
            $table->unsignedInteger('auto_send_latency_ms')->nullable()->after('auto_send_model');
        });
    }

    public function down(): void
    {
        Schema::table('account_deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'auto_send_decision', 'auto_send_reason', 'auto_send_scores',
                'auto_send_model', 'auto_send_latency_ms',
            ]);
        });

        Schema::table('bots', function (Blueprint $table) {
            $table->dropColumn('auto_send_mode');
        });
    }
};
