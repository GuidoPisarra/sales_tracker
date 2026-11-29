<?php

namespace App\Repository;

use PDO;

/**
 * Consultas del panel de administración de Kontia (dueños del SaaS, no de un
 * comercio). Cruzan todos los negocios: solo las usa AdminController, que
 * exige que el email del usuario esté en ADMIN_EMAILS.
 */
class AdminRepository extends BaseRepository
{
    /** Estados guardados en suscripcion.estado. */
    public const ESTADOS = ['prueba', 'activa', 'mora', 'suspendida', 'cancelada'];

    /**
     * @return array[] un registro por negocio con plan, estado, titular y último pago
     */
    public function negocios(string $buscar = '', string $estado = '', int $limite = 200): array
    {
        $where = [];
        $params = [];
        if ($buscar !== '') {
            $where[] = '(n.nombre LIKE :q OR t.email LIKE :q OR n.id_negocio = :qid OR n.id_negocio IN (SELECT id_negocio FROM negocio WHERE nombre LIKE :q))';
            $params[':q'] = '%' . $buscar . '%';
            $params[':qid'] = ctype_digit($buscar) ? (int) $buscar : -1;
        }
        // Las tiendas de ejemplo de "Probar sin registrarme" no son clientes.
        $where[] = 'n.id_negocio NOT IN (' . self::SQL_NEGOCIOS_DEMO . ')';
        if ($estado !== '') {
            $where[] = 's.estado = :estado';
            $params[':estado'] = $estado;
        }
        $sql = "SELECT n.id_negocio, n.nombre, n.sucursales,
                       s.estado, s.prueba_hasta, s.periodo_hasta, s.en_mora_desde, s.cancelada_en,
                       s.exento_limites, s.creada_en, (s.mp_preapproval_id IS NOT NULL) AS con_debito,
                       p.codigo AS plan, p.nombre AS plan_nombre, p.precio_mensual,
                       t.email AS email_titular, t.nombre_titular, t.ultimo_ingreso,
                       (SELECT x.telefono FROM negocio x WHERE x.id_negocio = n.id_negocio ORDER BY x.sucursal LIMIT 1) AS telefono,
                       (SELECT MAX(sp.sale_product_date) FROM sales_product sp WHERE sp.id_negocio = n.id_negocio AND sp.active = 0) AS ultima_venta,
                       (SELECT MAX(ps.fecha) FROM pago_suscripcion ps WHERE ps.id_negocio = n.id_negocio AND ps.estado = 'approved') AS ultimo_pago,
                       (SELECT COUNT(*) FROM product pr WHERE pr.id_negocio = n.id_negocio AND pr.activo = 0) AS productos,
                       (SELECT COUNT(*) FROM user uu WHERE uu.id_negocio = n.id_negocio AND (uu.eliminado = 0 OR uu.eliminado IS NULL)) AS usuarios
                FROM (SELECT g.id_negocio, g.sucursales,
                        (SELECT x.nombre FROM negocio x WHERE x.id_negocio = g.id_negocio ORDER BY x.sucursal LIMIT 1) AS nombre
                      FROM (SELECT id_negocio, COUNT(*) AS sucursales FROM negocio GROUP BY id_negocio) g) n
                LEFT JOIN suscripcion s ON s.id_negocio = n.id_negocio
                LEFT JOIN plan_suscripcion p ON p.id = s.id_plan
                LEFT JOIN (
                    SELECT id_negocio, MIN(email) AS email, MIN(name) AS nombre_titular, MAX(ultimo_ingreso) AS ultimo_ingreso
                    FROM user WHERE role LIKE '%ROLE_TITULAR%' AND (eliminado = 0 OR eliminado IS NULL)
                    GROUP BY id_negocio
                ) t ON t.id_negocio = n.id_negocio"
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY s.creada_en DESC, n.id_negocio DESC LIMIT ' . max(1, min($limite, 1000));
        $stmt = $this->get_bbdd()->prepare($sql);
        $stmt->execute($params);
        return array_map([self::class, 'conSenales'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Señales para escribirle a un cliente a tiempo:
     * - riesgo: en prueba o pagando y sin entrar hace 7 días o sin vender hace 14
     *   ('alto' si pasan las dos cosas, 'medio' si una).
     * - por_vencer: la prueba termina en los próximos 3 días.
     */
    public static function conSenales(array $n, ?\DateTimeImmutable $ahora = null): array
    {
        $ahora ??= new \DateTimeImmutable();
        $dias = fn (?string $fecha) => $fecha ? (int) floor(($ahora->getTimestamp() - strtotime($fecha)) / 86400) : null;
        $n['dias_sin_entrar'] = $dias($n['ultimo_ingreso'] ?? null);
        $n['dias_sin_vender'] = $dias($n['ultima_venta'] ?? null);
        $n['riesgo'] = null;
        if (in_array($n['estado'] ?? null, ['prueba', 'activa', 'mora'], true)) {
            $sinEntrar = $n['dias_sin_entrar'] === null || $n['dias_sin_entrar'] >= 7;
            $sinVender = $n['dias_sin_vender'] === null || $n['dias_sin_vender'] >= 14;
            $n['riesgo'] = $sinEntrar && $sinVender ? 'alto' : ($sinEntrar || $sinVender ? 'medio' : null);
        }
        $n['por_vencer'] = false;
        if (($n['estado'] ?? null) === 'prueba' && !empty($n['prueba_hasta'])) {
            $restan = (strtotime($n['prueba_hasta']) - $ahora->getTimestamp()) / 86400;
            $n['por_vencer'] = $restan >= 0 && $restan <= 3;
        }
        return $n;
    }

    /** Negocios de las tiendas de ejemplo (ver DemoService): se excluyen del panel. */
    private const SQL_NEGOCIOS_DEMO = "SELECT d.id_negocio FROM user d WHERE d.email LIKE 'demo%@kontia.app' AND d.id_negocio IS NOT NULL";

    /** Métricas generales para la cabecera del panel. */
    public function resumen(): array
    {
        $pdo = $this->get_bbdd();
        $uno = fn (string $sql) => $pdo->query($sql)->fetchColumn();

        $porEstado = [];
        foreach ($pdo->query('SELECT estado, COUNT(*) c FROM suscripcion WHERE id_negocio NOT IN (' . self::SQL_NEGOCIOS_DEMO . ') GROUP BY estado')->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $porEstado[$f['estado']] = (int) $f['c'];
        }
        $porPlan = [];
        foreach ($pdo->query(
            "SELECT p.codigo, COUNT(*) c FROM suscripcion s JOIN plan_suscripcion p ON p.id = s.id_plan
             WHERE s.estado = 'activa' AND s.exento_limites = 0 GROUP BY p.codigo"
        )->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $porPlan[$f['codigo']] = (int) $f['c'];
        }

        return [
            'negocios' => (int) $uno('SELECT COUNT(DISTINCT id_negocio) FROM negocio WHERE id_negocio NOT IN (' . self::SQL_NEGOCIOS_DEMO . ')'),
            'por_estado' => $porEstado,
            'pagos_por_plan' => $porPlan,
            'exentos' => (int) $uno('SELECT COUNT(*) FROM suscripcion WHERE exento_limites = 1 AND id_negocio NOT IN (' . self::SQL_NEGOCIOS_DEMO . ')'),
            // Ingreso mensual recurrente: suscripciones pagas activas (no exentas) por su precio.
            'ingreso_mensual' => (float) $uno(
                "SELECT COALESCE(SUM(p.precio_mensual), 0) FROM suscripcion s JOIN plan_suscripcion p ON p.id = s.id_plan
                 WHERE s.estado IN ('activa', 'mora') AND s.exento_limites = 0 AND s.mp_preapproval_id IS NOT NULL"
            ),
            'cobrado_mes' => (float) $uno(
                "SELECT COALESCE(SUM(monto), 0) FROM pago_suscripcion
                 WHERE estado = 'approved' AND fecha >= DATE_FORMAT(NOW(), '%Y-%m-01')"
            ),
            'altas_7_dias' => (int) $uno("SELECT COUNT(*) FROM auditoria WHERE accion = 'registro' AND creado_en >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
            'altas_30_dias' => (int) $uno("SELECT COUNT(*) FROM auditoria WHERE accion = 'registro' AND creado_en >= DATE_SUB(NOW(), INTERVAL 30 DAY)"),
            // De los que se registraron solos, cuántos llegaron a pagar alguna vez.
            'registrados_total' => (int) $uno("SELECT COUNT(DISTINCT id_negocio) FROM auditoria WHERE accion = 'registro'"),
            'registrados_que_pagaron' => (int) $uno(
                "SELECT COUNT(DISTINCT a.id_negocio) FROM auditoria a
                 JOIN pago_suscripcion ps ON ps.id_negocio = a.id_negocio AND ps.estado = 'approved'
                 WHERE a.accion = 'registro'"
            ),
            'bajas_30_dias' => (int) $uno("SELECT COUNT(*) FROM suscripcion WHERE cancelada_en >= DATE_SUB(NOW(), INTERVAL 30 DAY)"),
            'solicitudes_pendientes' => (int) $uno(
                "SELECT COUNT(*) FROM auditoria WHERE accion IN ('solicitud_arrepentimiento', 'solicitud_baja')
                 AND creado_en >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
            ),
        ];
    }

    /**
     * Cuántos negocios usan cada función (sin cancelados ni tiendas de ejemplo),
     * para saber qué se usa y qué no.
     */
    public function funciones(): array
    {
        $pdo = $this->get_bbdd();
        $base = "SELECT n.id_negocio FROM (SELECT DISTINCT id_negocio FROM negocio) n
            LEFT JOIN suscripcion s ON s.id_negocio = n.id_negocio
            WHERE (s.estado IS NULL OR s.estado <> 'cancelada') AND n.id_negocio NOT IN (" . self::SQL_NEGOCIOS_DEMO . ')';
        // Cada consulta devuelve los id_negocio que usan esa función.
        $usan = [
            'ventas_30_dias' => 'SELECT id_negocio FROM sales_product WHERE active = 0 AND sale_product_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)',
            'fotos' => 'SELECT id_negocio FROM producto_foto',
            'catalogo' => 'SELECT id_negocio FROM negocio_config WHERE catalogo_activo = 1',
            'consulta_precio' => 'SELECT id_negocio FROM negocio_config WHERE precios_activo = 1',
            'factura_electronica' => 'SELECT id_negocio FROM negocio_fiscal WHERE activo = 1',
            'cuenta_corriente' => 'SELECT id_negocio FROM clientes',
            'promos' => 'SELECT id_negocio FROM promo WHERE activo = 1',
            'conteo_stock' => 'SELECT id_negocio FROM conteo_stock',
            'proveedores' => 'SELECT id_negocio FROM proveedores',
            'egresos' => 'SELECT id_negocio FROM expense',
            'cambios' => 'SELECT id_negocio FROM cambios',
            'empleados' => "SELECT id_negocio FROM user WHERE role NOT LIKE '%ROLE_TITULAR%' AND (eliminado = 0 OR eliminado IS NULL)",
            'varias_sucursales' => 'SELECT id_negocio FROM negocio GROUP BY id_negocio HAVING COUNT(*) > 1',
            'asistente_ia' => 'SELECT id_negocio FROM uso_ia WHERE mensajes > 0',
            'face_id' => 'SELECT u.id_negocio FROM usuario_passkey k JOIN user u ON u.id = k.id_usuario',
        ];
        $r = ['total' => (int) $pdo->query("SELECT COUNT(*) FROM ($base) b")->fetchColumn(), 'funciones' => []];
        foreach ($usan as $clave => $sql) {
            try {
                $r['funciones'][$clave] = (int) $pdo->query("SELECT COUNT(*) FROM ($base) b WHERE b.id_negocio IN ($sql)")->fetchColumn();
            } catch (\Throwable $th) {
                // Tabla que todavía no existe en esta base (migración sin correr).
                $r['funciones'][$clave] = null;
            }
        }
        return $r;
    }

    /**
     * Errores del servidor (error_api) de los últimos días, agrupados por negocio y
     * por error, para ver si a alguien le está fallando algo antes de que se queje.
     * Cada error se registra como mucho una vez por hora (ver ErrorAvisoListener).
     */
    public function errores(int $dias = 14): array
    {
        $stmt = $this->get_bbdd()->prepare(
            "SELECT a.id_negocio, a.detalle, a.creado_en, u.email
             FROM auditoria a LEFT JOIN user u ON u.id = a.usuario_id
             WHERE a.accion = 'error_api' AND a.creado_en >= DATE_SUB(NOW(), INTERVAL :d DAY)
             ORDER BY a.id DESC LIMIT 2000"
        );
        $stmt->bindValue(':d', max(1, min($dias, 90)), PDO::PARAM_INT);
        $stmt->execute();
        $nombres = $this->get_bbdd()->query(
            'SELECT id_negocio, (SELECT x.nombre FROM negocio x WHERE x.id_negocio = g.id_negocio ORDER BY x.sucursal LIMIT 1) AS nombre
             FROM (SELECT DISTINCT id_negocio FROM negocio) g'
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $grupos = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $d = $f['detalle'] ? json_decode($f['detalle'], true) : [];
            $error = (string) ($d['error'] ?? '');
            $ruta = (string) ($d['ruta'] ?? '');
            $clave = ($f['id_negocio'] ?? '-') . '|' . $ruta . '|' . $error;
            if (!isset($grupos[$clave])) {
                $grupos[$clave] = [
                    'id_negocio' => $f['id_negocio'] !== null ? (int) $f['id_negocio'] : null,
                    'negocio' => $f['id_negocio'] !== null ? ($nombres[$f['id_negocio']] ?? null) : null,
                    'ruta' => $ruta,
                    'error' => $error,
                    'veces' => 0,
                    'ultima' => $f['creado_en'],
                    'usuarios' => [],
                ];
            }
            $grupos[$clave]['veces']++;
            if ($f['email'] && !in_array($f['email'], $grupos[$clave]['usuarios'], true)) {
                $grupos[$clave]['usuarios'][] = $f['email'];
            }
        }
        $lista = array_values($grupos);
        usort($lista, fn ($a, $b) => [$b['veces'], $b['ultima']] <=> [$a['veces'], $a['ultima']]);
        return $lista;
    }

    /** Email del titular de un negocio (para entrar como el cliente). */
    public function emailTitular(int $idNegocio): ?string
    {
        $stmt = $this->get_bbdd()->prepare("SELECT email FROM user WHERE id_negocio = :n AND role LIKE '%ROLE_TITULAR%'
            AND (eliminado = 0 OR eliminado IS NULL) ORDER BY id LIMIT 1");
        $stmt->execute([':n' => $idNegocio]);
        $email = $stmt->fetchColumn();
        return $email === false ? null : (string) $email;
    }

    /** @return array[] */
    public function pagos(int $idNegocio): array
    {
        $stmt = $this->get_bbdd()->prepare('SELECT mp_id, monto, estado, fecha FROM pago_suscripcion WHERE id_negocio = :n ORDER BY fecha DESC LIMIT 50');
        $stmt->execute([':n' => $idNegocio]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Cómo usa Kontia un negocio: cuentas, sucursales, productos y fotos, ventas
     * y qué funciones tiene activas. Cada bloque va por separado: si a una base le
     * falta una tabla (migración sin correr), ese bloque sale vacío y el resto anda.
     */
    public function uso(int $idNegocio): array
    {
        $pdo = $this->get_bbdd();
        $filas = function (string $sql) use ($pdo, $idNegocio): array {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute([':n' => $idNegocio]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $th) {
                return [];
            }
        };
        $una = fn (string $sql): array => $filas($sql)[0] ?? [];

        return [
            'cuentas' => $filas("SELECT name AS nombre, email, role LIKE '%ROLE_TITULAR%' AS titular, sucursal, ultimo_ingreso,
                    email_verificado, (eliminado = 1) AS eliminado
                FROM user WHERE id_negocio = :n ORDER BY titular DESC, eliminado, ultimo_ingreso DESC"),
            'sucursales' => $filas('SELECT sucursal, nombre FROM negocio WHERE id_negocio = :n ORDER BY sucursal'),
            'productos' => $una('SELECT COUNT(*) AS total,
                    SUM(quantity <= 0) AS sin_stock,
                    SUM(barcode IS NOT NULL AND barcode <> \'\') AS con_codigo,
                    MAX(fecha_actualizado) AS ultimo_cambio
                FROM product WHERE id_negocio = :n AND activo = 0'),
            'fotos' => $una('SELECT COUNT(*) AS fotos, COUNT(DISTINCT id_producto) AS productos_con_foto,
                    ROUND(SUM(bytes) / 1048576, 1) AS mb, MAX(creada_en) AS ultima
                FROM producto_foto WHERE id_negocio = :n'),
            // Productos con fotos: cuántas tiene cada uno y cuándo se subió la última.
            'fotos_por_producto' => $filas('SELECT p.id, p.description AS producto, p.size AS talle, COUNT(f.id) AS fotos,
                    ROUND(SUM(f.bytes) / 1024) AS kb, MAX(f.creada_en) AS ultima
                FROM producto_foto f JOIN product p ON p.id = f.id_producto
                WHERE f.id_negocio = :n GROUP BY p.id, p.description, p.size ORDER BY ultima DESC LIMIT 200'),
            'ventas' => $una('SELECT
                    COUNT(DISTINCT CASE WHEN sale_product_date >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN id_sale END) AS ventas_7,
                    COUNT(DISTINCT CASE WHEN sale_product_date >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN id_sale END) AS ventas_30,
                    SUM(CASE WHEN sale_product_date >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN quantity * price ELSE 0 END) AS monto_30,
                    COUNT(DISTINCT id_sale) AS ventas_total,
                    MIN(sale_product_date) AS primera, MAX(sale_product_date) AS ultima
                FROM sales_product WHERE id_negocio = :n AND active = 0'),
            'funciones' => [
                'catalogo' => $una('SELECT catalogo_activo AS activo, catalogo_slug AS link FROM negocio_config WHERE id_negocio = :n'),
                'consulta_precio' => $una('SELECT precios_activo AS activo FROM negocio_config WHERE id_negocio = :n'),
                'factura' => $una('SELECT activo, entorno, (SELECT COUNT(*) FROM factura f WHERE f.id_negocio = :n) AS emitidas
                    FROM negocio_fiscal WHERE id_negocio = :n'),
                'promos' => $una('SELECT COUNT(*) AS total, SUM(activo = 1) AS activas FROM promo WHERE id_negocio = :n'),
                'clientes_cta_cte' => $una('SELECT COUNT(*) AS total FROM clientes WHERE id_negocio = :n'),
                'proveedores' => $una('SELECT COUNT(*) AS total FROM proveedores WHERE id_negocio = :n'),
                'conteos' => $una("SELECT COUNT(*) AS total, SUM(estado = 'pendiente') AS pendientes FROM conteo_stock WHERE id_negocio = :n"),
                'cambios' => $una('SELECT COUNT(*) AS total FROM cambios WHERE id_negocio = :n'),
                'egresos' => $una('SELECT COUNT(*) AS total FROM expense WHERE id_negocio = :n'),
                'asistente_ia' => $una('SELECT COALESCE(SUM(mensajes), 0) AS mensajes FROM uso_ia WHERE id_negocio = :n'),
            ],
        ];
    }

    /** @return array[] últimos eventos de auditoría del negocio */
    public function actividad(int $idNegocio, int $limite = 30): array
    {
        $stmt = $this->get_bbdd()->prepare('SELECT a.accion, a.detalle, a.creado_en, a.ip, u.email AS usuario
            FROM auditoria a LEFT JOIN user u ON u.id = a.usuario_id
            WHERE a.id_negocio = :n ORDER BY a.id DESC LIMIT :l');
        $stmt->bindValue(':n', $idNegocio, PDO::PARAM_INT);
        $stmt->bindValue(':l', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(function ($f) {
            $f['detalle'] = $f['detalle'] ? json_decode($f['detalle'], true) : null;
            return $f;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array[] pedidos de arrepentimiento y de baja hechos desde la web pública */
    public function solicitudes(int $limite = 100): array
    {
        $stmt = $this->get_bbdd()->prepare(
            "SELECT id, id_negocio, accion, detalle, creado_en FROM auditoria
             WHERE accion IN ('solicitud_arrepentimiento', 'solicitud_baja')
             ORDER BY id DESC LIMIT :l"
        );
        $stmt->bindValue(':l', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(function ($f) {
            $f['detalle'] = $f['detalle'] ? json_decode($f['detalle'], true) : null;
            return $f;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function idNegocioPorEmailTitular(string $email): ?int
    {
        $stmt = $this->get_bbdd()->prepare(
            "SELECT id_negocio FROM user WHERE email = :e AND role LIKE '%ROLE_TITULAR%' AND (eliminado = 0 OR eliminado IS NULL) LIMIT 1"
        );
        $stmt->execute([':e' => $email]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function existeNegocio(int $idNegocio): bool
    {
        $stmt = $this->get_bbdd()->prepare('SELECT 1 FROM negocio WHERE id_negocio = :n LIMIT 1');
        $stmt->execute([':n' => $idNegocio]);
        return (bool) $stmt->fetchColumn();
    }
}
