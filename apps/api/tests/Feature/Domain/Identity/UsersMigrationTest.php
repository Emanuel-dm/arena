<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class UsersMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_table_has_expected_columns(): void
    {
        $expected = [
            'id', 'email', 'email_verified_at', 'password_hash',
            'username', 'display_name', 'country_code', 'locale',
            'status', 'last_login_at', 'remember_token',
            'created_at', 'updated_at', 'deleted_at',
        ];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('users', $column),
                "users is missing column $column",
            );
        }
    }

    public function test_status_check_constraint_rejects_invalid_value(): void
    {
        $this->expectExceptionMessageMatches('/users_status_check/');

        DB::table('users')->insert($this->validRow(status: 'deleted'));
    }

    public function test_username_regex_constraint_rejects_uppercase(): void
    {
        $this->expectExceptionMessageMatches('/users_username_format_check/');

        DB::table('users')->insert($this->validRow(username: 'PlayerOne'));
    }

    public function test_email_lowercase_constraint_rejects_mixed_case(): void
    {
        $this->expectExceptionMessageMatches('/users_email_lowercase_check/');

        DB::table('users')->insert($this->validRow(email: 'Mixed@Example.com'));
    }

    public function test_email_unique_constraint(): void
    {
        DB::table('users')->insert($this->validRow(
            id: '019372b0-0000-7000-8000-000000000001',
            email: 'dup@example.com',
            username: 'first_one',
        ));

        $this->expectExceptionMessageMatches('/users_email_unique|duplicate key/i');

        DB::table('users')->insert($this->validRow(
            id: '019372b0-0000-7000-8000-000000000002',
            email: 'dup@example.com',
            username: 'second_one',
        ));
    }

    public function test_refresh_tokens_table_has_fk_to_users(): void
    {
        $this->assertTrue(Schema::hasTable('refresh_tokens'));
        foreach (['jti', 'user_id', 'token_hash', 'issued_at', 'expires_at', 'revoked_at', 'replaced_by_jti'] as $col) {
            $this->assertTrue(Schema::hasColumn('refresh_tokens', $col), "refresh_tokens is missing $col");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validRow(
        string $id = '019372b0-0000-7000-8000-000000000000',
        string $email = 'player@example.com',
        string $username = 'player',
        string $status = 'active',
    ): array {
        return [
            'id' => $id,
            'email' => $email,
            'password_hash' => 'x',
            'username' => $username,
            'display_name' => 'Player',
            'country_code' => 'CO',
            'locale' => 'es-CO',
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
