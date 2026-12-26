<?php

use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'targets.manage';

    public function up(): void
    {
        // One amount per year for the company (no user) and for each staff member.
        Schema::create('sales_targets', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('year');
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->decimal('amount', 14, 2);
            $t->foreignId('set_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['year', 'user_id']);
        });
        DB::statement('create unique index sales_targets_company_year on sales_targets (year) where user_id is null');

        // Existing installations: give the default roles the new right.
        if (DB::table('roles')->exists()) {
            [$group, $name] = Access::PERMISSIONS[self::PERMISSION];
            DB::table('permissions')->updateOrInsert(['key' => self::PERMISSION], ['group' => $group, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            $permission = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
            foreach (DB::table('roles')->whereIn('key', ['super_admin', 'management'])->pluck('id') as $role) {
                DB::table('permission_role')->insertOrIgnore(['permission_id' => $permission, 'role_id' => $role]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_targets');
        DB::table('permissions')->where('key', self::PERMISSION)->delete();
    }
};