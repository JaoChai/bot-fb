<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "วันหยุดทีมงาน" — ตารางใหม่ 2 ตาราง ย้อนกลับได้ 100% ไม่แก้ตารางเดิม
 *
 * - bot_holidays: ช่วงวันหยุดต่อบอท (start_date/end_date รวมขอบทั้งสองวัน ตามโซนเวลาของบอท)
 * - bot_holiday_notifications: กันส่งข้อความวันหยุดซ้ำแบบ atomic (unique + insertOrIgnore)
 *   รองรับลูกค้าใหม่ที่ยังไม่มีแถว conversations จึงใช้ external_customer_id ไม่ผูก conversation
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('bots')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->text('message')->nullable();
            $table->timestamps();
            $table->index(['bot_id', 'start_date', 'end_date']);
        });

        Schema::create('bot_holiday_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_holiday_id')->constrained('bot_holidays')->cascadeOnDelete();
            $table->foreignId('bot_id')->constrained('bots')->cascadeOnDelete();
            $table->string('channel_type', 20)->default('line');
            $table->string('external_customer_id');
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->timestamp('notified_at');
            $table->unique(['bot_holiday_id', 'channel_type', 'external_customer_id'], 'bot_holiday_notif_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_holiday_notifications');
        Schema::dropIfExists('bot_holidays');
    }
};
