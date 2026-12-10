<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts sign in with a username (for example "tony.basatan") instead of a university email.
 * Existing emails keep the part before "@"; a clash gets the account id appended.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'email')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('email', 'username');
        });

        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'username']) as $user) {
            $username = strtolower(strstr($user->username, '@', true) ?: $user->username);
            $username = preg_replace('/[^a-z0-9._-]/', '', $username) ?: "user{$user->id}";
            if (isset($taken[$username])) {
                $username .= ".{$user->id}";
            }
            $taken[$username] = true;

            DB::table('users')->where('id', $user->id)->update(['username' => $username]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 50)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'username')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 255)->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('username', 'email');
        });
        DB::table('users')->update(['email' => DB::raw("CONCAT(email, '@nvsu.edu.ph')")]);
    }
};
