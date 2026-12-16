<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->string('storage_path', 500)->nullable()->after('document_url');
            $table->string('original_filename', 255)->nullable()->after('storage_path');
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE agreements MODIFY COLUMN type ENUM('nda','mou','contract','renewal') NOT NULL");
        }
    }

    public function down(): void
    {
        Schema::table('agreements', function (Blueprint $table) {
            $table->dropColumn(['storage_path', 'original_filename']);
        });

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE agreements MODIFY COLUMN type ENUM('nda','mou','contract') NOT NULL");
        }
    }
};