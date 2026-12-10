<?php

declare(strict_types=1);

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Support\Normalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->string('email', 190)->unique();
            $table->timestamp('email_verified_at')->nullable();

            $table->string('password_hash');

            $table->string('username', 30)->unique();
            $table->string('display_name', 60);

            $table->string('country_code', 2)->default('CO');
            $table->string('locale', 5)->default('es-CO');

            $table->string('status', 20)->default(UserStatus::Active->value);

            $table->timestamp('last_login_at')->nullable();

            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('country_code');
            $table->index('deleted_at');
        });

        // CHECK constraints a nivel DB para defensa en profundidad.
        $statusList = "'" . implode("','", UserStatus::values()) . "'";
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ($statusList))");

        // Formato de username: [a-z0-9_]{3,30}. Regex sin delimitadores para Postgres.
        $usernameRegex = trim(Normalizer::USERNAME_REGEX, '/');
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_username_format_check CHECK (username ~ '$usernameRegex')");

        // Email: debe tener arroba y al menos un punto en el dominio. Validacion minima,
        // no pretende ser RFC 5322 completo; la validacion real vive en FormRequest.
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_email_shape_check CHECK (email ~ '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$')");

        // Email debe venir ya en lowercase: defensa adicional.
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_email_lowercase_check CHECK (email = lower(email))");
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
