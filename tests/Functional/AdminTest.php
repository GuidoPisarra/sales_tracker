<?php

namespace App\Tests\Functional;

use App\Tests\KontiaTestCase;

class AdminTest extends KontiaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_ENV['ADMIN_EMAILS'] = 'Dueno@Kontia.test, otro@kontia.test';
        $this->crearNegocio(1, [1], 'fundador');
        $this->crearUsuario('dueno@kontia.test', 1);
        $this->crearNegocio(2, [1, 2], 'pro', 'prueba', date('Y-m-d H:i:s', strtotime('+2 days')));
        $this->crearUsuario('cliente@test.com', 2);
    }

    protected function tearDown(): void
    {
        unset($_ENV['ADMIN_EMAILS']);
        parent::tearDown();
    }

    public function testSoloEntranLosEmailsDeAdminEmails(): void
    {
        [$codigo] = $this->pedir('GET', '/api/admin/negocios', null, $this->tokenPara('cliente@test.com'));
        $this->assertSame(403, $codigo);
        [$codigo] = $this->pedir('GET', '/api/admin/negocios');
        $this->assertSame(401, $codigo);

        [$codigo, $json] = $this->pedir('GET', '/api/admin/negocios', null, $this->tokenPara('dueno@kontia.test'));
        $this->assertSame(200, $codigo);
        $this->assertCount(2, $json['datos']);
        $n2 = array_values(array_filter($json['datos'], fn ($f) => (int) $f['id_negocio'] === 2))[0];
        $this->assertSame('cliente@test.com', $n2['email_titular']);
        $this->assertSame(2, (int) $n2['sucursales']);
        $this->assertSame('pro', $n2['plan']);

        [$codigo, $json] = $this->pedir('GET', '/api/suscripcion', null, $this->tokenPara('dueno@kontia.test'));
        $this->assertTrue($json['datos']['admin_kontia']);
        [, $json] = $this->pedir('GET', '/api/suscripcion', null, $this->tokenPara('cliente@test.com'));
        $this->assertFalse($json['datos']['admin_kontia']);
    }

    public function testResumenYBusqueda(): void
    {
        $token = $this->tokenPara('dueno@kontia.test');
        [$codigo, $json] = $this->pedir('GET', '/api/admin/resumen', null, $token);
        $this->assertSame(200, $codigo);
        $this->assertSame(2, $json['datos']['negocios']);
        $this->assertSame(1, $json['datos']['por_estado']['prueba']);

        [, $json] = $this->pedir('GET', '/api/admin/negocios?q=cliente', null, $token);
        $this->assertCount(1, $json['datos']);
        [, $json] = $this->pedir('GET', '/api/admin/negocios?estado=prueba', null, $token);
        $this->assertCount(1, $json['datos']);

        [$codigo, $json] = $this->pedir('GET', '/api/admin/negocios/2', null, $token);
        $this->assertSame(200, $codigo);
        $this->assertSame(2, (int) $json['datos']['negocio']['id_negocio']);
        [$codigo] = $this->pedir('GET', '/api/admin/negocios/99', null, $token);
        $this->assertSame(404, $codigo);
    }

    public function testExtenderPruebaCambiarPlanYCancelar(): void
    {
        $token = $this->tokenPara('dueno@kontia.test');
        [$codigo, $json] = $this->pedir('POST', '/api/admin/negocios/2/prueba', ['dias' => 10], $token);
        $this->assertSame(200, $codigo);
        $hasta = new \DateTimeImmutable($json['datos']['prueba_hasta']);
        $this->assertGreaterThan(new \DateTimeImmutable('+11 days'), $hasta);

        [$codigo] = $this->pedir('POST', '/api/admin/negocios/2/plan', ['plan' => 'premium', 'sin_limites' => true], $token);
        $this->assertSame(200, $codigo);
        $s = $this->pdo()->query('SELECT s.estado, s.exento_limites, p.codigo FROM suscripcion s JOIN plan_suscripcion p ON p.id = s.id_plan WHERE id_negocio = 2')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(['estado' => 'activa', 'exento_limites' => 1, 'codigo' => 'premium'], ['estado' => $s['estado'], 'exento_limites' => (int) $s['exento_limites'], 'codigo' => $s['codigo']]);

        [$codigo] = $this->pedir('POST', '/api/admin/negocios/2/plan', ['plan' => 'inventado'], $token);
        $this->assertSame(400, $codigo);

        [$codigo] = $this->pedir('POST', '/api/admin/negocios/2/cancelar', [], $token);
        $this->assertSame(200, $codigo);
        $this->assertSame('cancelada', $this->pdo()->query('SELECT estado FROM suscripcion WHERE id_negocio = 2')->fetchColumn());

        $acciones = $this->pdo()->query("SELECT accion FROM auditoria WHERE accion LIKE 'admin_%' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['admin_extender_prueba', 'admin_cambio_plan', 'admin_cancelar'], $acciones);
    }

    public function testUnClienteNoPuedeCambiarseElPlan(): void
    {
        [$codigo] = $this->pedir('POST', '/api/admin/negocios/2/plan', ['plan' => 'premium', 'sin_limites' => true], $this->tokenPara('cliente@test.com'));
        $this->assertSame(403, $codigo);
    }

    public function testNombreDeLaCasaCentralYSenales(): void
    {
        // La sucursal 2 se llama distinto: el nombre del negocio es el de la casa central.
        $this->pdo()->prepare("UPDATE negocio SET nombre = 'aaa sucursal' WHERE id_negocio = 2 AND sucursal = 2")->execute();
        $this->pdo()->prepare("UPDATE negocio SET nombre = 'Rocío Deco' WHERE id_negocio = 2 AND sucursal = 1")->execute();
        [, $json] = $this->pedir('GET', '/api/admin/negocios', null, $this->tokenPara('dueno@kontia.test'));
        $n2 = array_values(array_filter($json['datos'], fn ($f) => (int) $f['id_negocio'] === 2))[0];
        $this->assertSame('Rocío Deco', $n2['nombre']);
        // En prueba que vence en 2 días, sin ventas: por vencer y en riesgo.
        $this->assertTrue($n2['por_vencer']);
        $this->assertNotNull($n2['riesgo']);
        // Se busca también por el nombre de otra sucursal.
        [, $json] = $this->pedir('GET', '/api/admin/negocios?q=aaa', null, $this->tokenPara('dueno@kontia.test'));
        $this->assertCount(1, $json['datos']);
    }

    public function testSenalesDeRiesgo(): void
    {
        $ahora = new \DateTimeImmutable('2026-12-01 12:00:00');
        $activo = ['estado' => 'activa', 'prueba_hasta' => null, 'ultimo_ingreso' => '2026-11-30 10:00:00', 'ultima_venta' => '2026-11-30 10:00:00'];
        $this->assertNull(\App\Repository\AdminRepository::conSenales($activo, $ahora)['riesgo']);
        $sinEntrar = ['ultimo_ingreso' => '2026-11-20 10:00:00'] + $activo;
        $this->assertSame('medio', \App\Repository\AdminRepository::conSenales($sinEntrar, $ahora)['riesgo']);
        $nada = ['ultimo_ingreso' => '2026-11-20 10:00:00', 'ultima_venta' => null] + $activo;
        $this->assertSame('alto', \App\Repository\AdminRepository::conSenales($nada, $ahora)['riesgo']);
        $cancelado = ['estado' => 'cancelada'] + $nada;
        $this->assertNull(\App\Repository\AdminRepository::conSenales($cancelado, $ahora)['riesgo']);
    }

    public function testFuncionesYErrores(): void
    {
        $token = $this->tokenPara('dueno@kontia.test');
        $this->insertar('INSERT INTO clientes (nombre, id_negocio) VALUES (?, 2)', ['Ana']);
        [$codigo, $json] = $this->pedir('GET', '/api/admin/funciones', null, $token);
        $this->assertSame(200, $codigo);
        $this->assertSame(2, $json['datos']['total']);
        $this->assertSame(1, $json['datos']['funciones']['cuenta_corriente']);
        $this->assertSame(1, $json['datos']['funciones']['varias_sucursales']);

        $detalle = json_encode(['error' => 'PDOException: algo (X.php:1)', 'ruta' => 'POST /api/salesProduct/salesProduct']);
        $this->insertar("INSERT INTO auditoria (id_negocio, accion, detalle) VALUES (2, 'error_api', ?)", [$detalle]);
        $this->insertar("INSERT INTO auditoria (id_negocio, accion, detalle) VALUES (2, 'error_api', ?)", [$detalle]);
        [$codigo, $json] = $this->pedir('GET', '/api/admin/errores', null, $token);
        $this->assertSame(200, $codigo);
        $this->assertCount(1, $json['datos']);
        $this->assertSame(2, $json['datos'][0]['veces']);
        $this->assertSame('Negocio 2 suc 1', $json['datos'][0]['negocio']);
    }

    public function testVerComoElClienteEsSoloLectura(): void
    {
        $this->pdo()->prepare("UPDATE user SET ultimo_ingreso = '2026-01-01 00:00:00' WHERE email = 'cliente@test.com'")->execute();
        [$codigo, $json] = $this->pedir('POST', '/api/admin/negocios/2/ver-como', [], $this->tokenPara('dueno@kontia.test'));
        $this->assertSame(200, $codigo);
        $this->assertSame(2, (int) $json['id_negocio']);
        $this->assertSame('dueno@kontia.test', $json['soporte']['admin']);
        $token = $json['token'];

        // Puede mirar…
        [$codigo] = $this->pedir('GET', '/api/suscripcion', null, $token);
        $this->assertSame(200, $codigo);
        // …pero no cambiar nada.
        [$codigo, $json] = $this->pedir('POST', '/api/preferencias/inicio_accesos', ['valor' => ['vender']], $token);
        $this->assertSame(403, $codigo);
        $this->assertSame('solo_lectura', $json['datos']['codigo']);

        // Queda en la bitácora y no cuenta como ingreso del cliente.
        $this->assertSame(1, (int) $this->pdo()->query("SELECT COUNT(*) FROM auditoria WHERE accion = 'admin_ver_como' AND id_negocio = 2")->fetchColumn());
        $this->assertSame('2026-01-01 00:00:00', $this->pdo()->query("SELECT ultimo_ingreso FROM user WHERE email = 'cliente@test.com'")->fetchColumn());

        // Un cliente no puede entrar como otro.
        [$codigo] = $this->pedir('POST', '/api/admin/negocios/1/ver-como', [], $this->tokenPara('cliente@test.com'));
        $this->assertSame(403, $codigo);
    }

    public function testLasTiendasDeEjemploNoAparecen(): void
    {
        $this->crearNegocio(7);
        $this->crearUsuario('demo+1764000000.abcdef12@kontia.app', 7);
        [, $json] = $this->pedir('GET', '/api/admin/negocios', null, $this->tokenPara('dueno@kontia.test'));
        $this->assertCount(2, $json['datos']);
        [, $json] = $this->pedir('GET', '/api/admin/resumen', null, $this->tokenPara('dueno@kontia.test'));
        $this->assertSame(2, $json['datos']['negocios']);
    }
}
