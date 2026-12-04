<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Laravel 10 drops columns via doctrine/dbal (not a dependency of this package)
        // unless native schema operations are enabled. The method is absent on 11+,
        // where native operations are already the default.
        if (method_exists(Schema::getFacadeRoot(), 'useNativeSchemaOperationsIfPossible')) {
            Schema::useNativeSchemaOperationsIfPossible();
        }

        if (Schema::hasColumn('ai_chatbox_rag_chunks', 'embedding')) {
            Schema::table('ai_chatbox_rag_chunks', function (Blueprint $table) {
                $table->dropColumn('embedding');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('ai_chatbox_rag_chunks', 'embedding')) {
            Schema::table('ai_chatbox_rag_chunks', function (Blueprint $table) {
                $table->longText('embedding')->nullable()->after('content');
            });
        }
    }
};
