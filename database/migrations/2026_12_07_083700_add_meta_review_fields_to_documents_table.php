<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            if (! Schema::hasColumn('documents', 'meta_confidence')) {
                $table->decimal('meta_confidence', 4, 3)->nullable()->after('meta_source');
            }
            if (! Schema::hasColumn('documents', 'needs_review')) {
                $table->boolean('needs_review')->default(false)->after('meta_confidence');
                $table->index('needs_review');
            }
            if (! Schema::hasColumn('documents', 'meta_reviewed_at')) {
                $table->timestamp('meta_reviewed_at')->nullable()->after('needs_review');
            }
            if (! Schema::hasColumn('documents', 'meta_reviewed_by')) {
                $table->foreignId('meta_reviewed_by')->nullable()->after('meta_reviewed_at')
                    ->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            if (Schema::hasColumn('documents', 'meta_reviewed_by')) {
                $table->dropConstrainedForeignId('meta_reviewed_by');
            }
            foreach (['meta_reviewed_at', 'needs_review', 'meta_confidence'] as $column) {
                if (Schema::hasColumn('documents', $column)) {
                    if ($column === 'needs_review') {
                        $table->dropIndex(['needs_review']);
                    }
                    $table->dropColumn($column);
                }
            }
        });
    }
};
