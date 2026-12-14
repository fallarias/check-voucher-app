<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('id_number');
            $table->string('submitted_by');
            $table->string('particulars');
            $table->string('email')->nullable();
            $table->unsignedBigInteger('document_id');
            $table->unsignedBigInteger('office_id');
            $table->unsignedBigInteger('fund_id');
            $table->decimal('amount', 14, 2);
            $table->decimal('new_amount', 14, 2)->nullable();
            $table->string('payee_name');
            $table->string('payee_email');
            $table->string('status');
            $table->string('check_number')->nullable();
            $table->string('dv_number');
            $table->boolean('is_cancelled')->default(false);
            $table->timestamp('date_check')->nullable();
            $table->date('date_voucher');
            $table->timestamps();

            $table->foreign('document_id')->references('id')->on('documents')->onDelete('cascade');
            $table->foreign('office_id')->references('id')->on('offices')->onDelete('cascade');
            $table->foreign('fund_id')->references('id')->on('funds')->onDelete('cascade');

            $table->index(['status', 'is_cancelled'], 'vouchers_status_cancelled_idx');
            $table->index('check_number', 'vouchers_check_number_idx');
            $table->index('dv_number', 'vouchers_dv_number_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
