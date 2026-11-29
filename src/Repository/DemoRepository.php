<?php

namespace App\Repository;

use PDO;

/**
 * Datos del negocio de ejemplo ("Probar sin registrarme"). Ver DemoService.
 */
class DemoRepository extends BaseRepository
{
    public function usuario(string $email): ?array
    {
        $stmt = $this->get_bbdd()->prepare('SELECT id, id_negocio FROM user WHERE email = :e AND eliminado = 0');
        $stmt->execute([':e' => $email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Crea negocio, usuario titular y suscripción sin límites. Devuelve [id_negocio, id_usuario]. */
    public function crearCuenta(string $email, string $nombreNegocio): array
    {
        $pdo = $this->get_bbdd();
        $pdo->beginTransaction();
        try {
            $max = (int) $pdo->query('SELECT GREATEST(COALESCE((SELECT MAX(id_negocio) FROM negocio), 0), COALESCE((SELECT MAX(id_negocio) FROM suscripcion), 0))')->fetchColumn();
            $idNegocio = $max + 1;
            $plan = (int) $pdo->query("SELECT id FROM plan_suscripcion WHERE codigo = 'premium' LIMIT 1")->fetchColumn() ?: null;
            $pdo->prepare('INSERT INTO negocio (id_negocio, sucursal, nombre, id_plan) VALUES (?, 1, ?, ?)')
                ->execute([$idNegocio, $nombreNegocio, $plan]);
            $pdo->prepare(
                "INSERT INTO user (name, email, password, role, id_negocio, sucursal, eliminado, asistente_ia, email_verificado)
                 VALUES ('Tienda de ejemplo', ?, ?, '[\"ROLE_TITULAR\"]', ?, 1, 0, 0, 1)"
            )->execute([$email, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $idNegocio]);
            $idUsuario = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO suscripcion (id_negocio, id_plan, estado, exento_limites) VALUES (?, ?, 'activa', 1)")
                ->execute([$idNegocio, $plan]);
            $pdo->commit();
            return [$idNegocio, $idUsuario];
        } catch (\Throwable $th) {
            $pdo->rollBack();
            throw $th;
        }
    }

    /** Usuarios de las tiendas de ejemplo: [email, id, id_negocio] de los que coinciden con el patrón LIKE. */
    public function usuariosDemo(string $patron): array
    {
        $stmt = $this->get_bbdd()->prepare('SELECT id, email, id_negocio FROM user WHERE email LIKE :p');
        $stmt->execute([':p' => $patron]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Emails de todas las cuentas de un negocio (para confirmar que es solo de ejemplo antes de borrarlo). */
    public function emailsDelNegocio(int $idNegocio): array
    {
        $stmt = $this->get_bbdd()->prepare('SELECT email FROM user WHERE id_negocio = :n');
        $stmt->execute([':n' => $idNegocio]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Borra una tienda de ejemplo entera: sus datos, la cuenta y el negocio.
     * Solo para negocios de ejemplo (lo controla DemoService).
     */
    public function borrarNegocio(int $idNegocio): void
    {
        $pdo = $this->get_bbdd();
        $tablas = $pdo->query(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id_negocio'"
        )->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        try {
            // Tablas sin id_negocio que cuelgan de otras del negocio: van primero.
            foreach ([
                'DELETE FROM conteo_stock_item WHERE id_conteo IN (SELECT id FROM conteo_stock WHERE id_negocio = ?)',
                'DELETE FROM pagos WHERE id_persona IN (SELECT id FROM clientes WHERE id_negocio = ?)',
                'DELETE FROM promo_producto WHERE id_promo IN (SELECT id FROM promo WHERE id_negocio = ?)',
                'DELETE FROM escaneo_codigo WHERE id_sesion IN (SELECT id FROM escaneo_sesion WHERE id_negocio = ?)',
                'DELETE FROM escaneo_foto WHERE id_sesion IN (SELECT id FROM escaneo_sesion WHERE id_negocio = ?)',
                'DELETE FROM usuario_preferencia WHERE id_usuario IN (SELECT id FROM user WHERE id_negocio = ?)',
                'DELETE FROM usuario_passkey WHERE id_usuario IN (SELECT id FROM user WHERE id_negocio = ?)',
                'DELETE FROM passkey_desafio WHERE id_usuario IN (SELECT id FROM user WHERE id_negocio = ?)',
            ] as $sql) {
                $pdo->prepare($sql)->execute([$idNegocio]);
            }
            foreach ($tablas as $tabla) {
                $pdo->prepare("DELETE FROM `$tabla` WHERE id_negocio = ?")->execute([$idNegocio]);
            }
            $pdo->commit();
        } catch (\Throwable $th) {
            $pdo->rollBack();
            throw $th;
        }
    }

    public function insertar(string $sql, array $params): int
    {
        $pdo = $this->get_bbdd();
        $pdo->prepare($sql)->execute($params);
        return (int) $pdo->lastInsertId();
    }

    public function transaccion(callable $accion): void
    {
        $pdo = $this->get_bbdd();
        $pdo->beginTransaction();
        try {
            $accion();
            $pdo->commit();
        } catch (\Throwable $th) {
            $pdo->rollBack();
            throw $th;
        }
    }
}
