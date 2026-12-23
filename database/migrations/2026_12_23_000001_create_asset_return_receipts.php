<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep historical IDs even after an asset or a user is purged.
        Schema::create('asset_return_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('asset_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('company_id')->nullable();
            $table->unsignedInteger('user_company_id')->nullable();
            $table->char('assignment_version', 64)->unique();
            $table->string('protocol', 32)->unique();
            $table->char('verification_token', 64)->unique();
            $table->string('reason', 32);
            $table->boolean('physically_received');
            $table->dateTime('effective_at');
            $table->json('snapshot');
            $table->string('status', 16)->default('pending');
            $table->char('pdf_sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['asset_id', 'id']);
            $table->index(['user_id', 'id']);
        });

        // Keep the original in the same backup/transaction as the receipt. Lists never load the file.
        Schema::create('asset_return_documents', function (Blueprint $table) {
            $table->foreignId('receipt_id')->primary()->constrained('asset_return_receipts');
            $table->longText('pdf_base64');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_return_documents');
        Schema::dropIfExists('asset_return_receipts');
    }
};
