<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grava_banco', function (Blueprint $table) {
            $table->foreignId('forma_pagamento_id')->nullable()->after('banco_id')
                ->constrained('formas_pagamento')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('grava_banco', function (Blueprint $table) {
            $table->dropConstrainedForeignId('forma_pagamento_id');
        });
    }
};
