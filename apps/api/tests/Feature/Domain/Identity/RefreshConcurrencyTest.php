<?php

declare(strict_types=1);

namespace Tests\Feature\Domain\Identity;

use App\Domain\Identity\Models\RefreshToken;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\RefreshTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Cobertura de la politica de concurrencia de rotacion.
 *
 * NOTA sobre paralelismo real:
 * PHPUnit + Laravel RefreshDatabase envuelve cada test en una transaccion
 * que hace rollback al final. Esto impide que dos conexiones distintas
 * observen el estado commiteado de la otra dentro del mismo test. Por eso
 * estos tests reproducen determinísticamente el estado post-COMMIT del
 * "request A" y ejecutan "request B" contra ese estado — equivalente al
 * outcome observable de una rotacion concurrente. La garantia de serializacion
 * real queda cubierta por `DB::transaction` + `lockForUpdate` + `UNIQUE(token_hash)`.
 */
final class RefreshConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $suffix = 'cc'): User
    {
        return User::create([
            'email' => "u_$suffix@example.com",
            'username' => "user_$suffix",
            'display_name' => 'U',
            'password_hash' => Hash::make('secret'),
        ]);
    }

    public function test_duplicate_refresh_within_grace_does_not_revoke_family(): void
    {
        $user = $this->makeUser('grace');
        $svc = new RefreshTokenService(concurrencyGraceSeconds: 10);

        $t1 = $svc->issueNewFamily($user);                 // familia F
        $t2 = $svc->rotate($t1['token']);                  // Request A: rota con exito
        $this->assertNotNull($t2);

        // Request B llega inmediatamente despues con el MISMO token t1.
        $result = $svc->rotate($t1['token']);

        $this->assertNull($result, 'B debe devolver null (no emitir descendiente)');

        // Clave: la familia NO debe estar revocada; t2 sigue vivo.
        $this->assertNull(
            RefreshToken::find($t2['jti'])->revoked_at,
            'El descendiente legitimo de A no debe ser revocado por la doble peticion.',
        );

        // t1 sigue revocado (eso lo hizo A), pero la familia como tal no.
        $this->assertNotNull(RefreshToken::find($t1['jti'])->revoked_at);

        // Prueba de vida: t2 sigue siendo rotable.
        $t3 = $svc->rotate($t2['token']);
        $this->assertNotNull($t3, 'La familia debe seguir operativa tras la doble peticion');
        $this->assertSame($t1['family_id'], $t3['family_id']);
    }

    public function test_reuse_outside_grace_window_still_revokes_family(): void
    {
        $user = $this->makeUser('nogr');
        $svc = new RefreshTokenService(concurrencyGraceSeconds: 10);

        $t1 = $svc->issueNewFamily($user);
        $t2 = $svc->rotate($t1['token']);
        $this->assertNotNull($t2);

        // Simular que la rotacion de A ocurrio hace tiempo (fuera de la ventana).
        RefreshToken::where('jti', $t1['jti'])->update([
            'revoked_at' => Carbon::now()->subSeconds(60),
        ]);

        // Un nuevo intento con t1 ahora es reuso real.
        $result = $svc->rotate($t1['token']);
        $this->assertNull($result);

        $this->assertNotNull(
            RefreshToken::find($t2['jti'])->revoked_at,
            'Fuera de la ventana de gracia, la familia completa debe ser revocada',
        );
    }

    public function test_grace_window_is_configurable_and_respected(): void
    {
        $user = $this->makeUser('conf');
        // Ventana de 1 segundo.
        $svc = new RefreshTokenService(concurrencyGraceSeconds: 1);

        $t1 = $svc->issueNewFamily($user);
        $t2 = $svc->rotate($t1['token']);
        $this->assertNotNull($t2);

        // Mover la revocacion 5s al pasado (fuera de la ventana de 1s).
        RefreshToken::where('jti', $t1['jti'])->update([
            'revoked_at' => Carbon::now()->subSeconds(5),
        ]);

        $svc->rotate($t1['token']);

        $this->assertNotNull(RefreshToken::find($t2['jti'])->revoked_at);
    }

    public function test_concurrent_requests_cannot_both_produce_valid_descendants(): void
    {
        // Esta propiedad la garantiza UNIQUE(token_hash) + lockForUpdate dentro
        // de transaccion. Aqui comprobamos que tras una rotacion exitosa solo
        // existe UN descendiente no-revocado para ese padre.
        $user = $this->makeUser('uniq');
        $svc = new RefreshTokenService();

        $t1 = $svc->issueNewFamily($user);
        $svc->rotate($t1['token']);
        $svc->rotate($t1['token']); // Segunda rotacion: null (grace o reuse).

        $descendants = RefreshToken::where('family_id', $t1['family_id'])
            ->where('jti', '!=', $t1['jti'])
            ->whereNull('revoked_at')
            ->count();

        $this->assertLessThanOrEqual(
            1,
            $descendants,
            'Solo puede existir un descendiente activo por padre tras rotacion',
        );
    }

    public function test_long_gap_reuse_still_revokes_and_sibling_chain_preserved_for_other_family(): void
    {
        $user = $this->makeUser('fam2');
        $svc = new RefreshTokenService(concurrencyGraceSeconds: 10);

        $a1 = $svc->issueNewFamily($user);          // familia A
        $a2 = $svc->rotate($a1['token']);
        $b1 = $svc->issueNewFamily($user);          // familia B (otro dispositivo)

        // Mover revocacion de a1 fuera de la ventana para que sea reuso real.
        RefreshToken::where('jti', $a1['jti'])->update([
            'revoked_at' => Carbon::now()->subSeconds(30),
        ]);

        $this->assertNull($svc->rotate($a1['token']));

        // Familia A muerta; familia B intacta.
        $this->assertNotNull(RefreshToken::find($a2['jti'])->revoked_at);
        $this->assertNull(RefreshToken::find($b1['jti'])->revoked_at);
    }
}
