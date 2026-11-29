<?php

namespace App\Controller;

use App\Repository\ProductsRepository;
use App\Repository\ReportRepository;
use App\Service\PreciosService;
use App\Service\ReportService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/report')]
class ReportController extends BaseController
{

    #[Route('/salesProduct', name: 'app_salesProduct_report_token', defaults: ['id_negocio' => null], methods: ['GET'])]
    #[Route('/salesProduct/{id_negocio}', name: 'app_salesProduct_report', requirements: ['id_negocio' => '\d+'], methods: ['GET'])]
    public function salesProduct_report(Request $request, ValidatorInterface $validator, ReportService $report_service, ?int $id_negocio): JsonResponse
    {
        $id_negocio ??= $this->idNegocioUsuarioActual();
        if ($check = $this->negocioPermitido($id_negocio)) {
            return $check;
        }

        try {
            [$desde, $hasta] = self::rangoFechas($request);
            $report_sales_product = $report_service->report_salesProduct($id_negocio, $desde, $hasta);
            return $this->respuesta(200, $report_sales_product, []);
        } catch (\Throwable $th) {
            return $this->respuesta(400, [], ['Ocurrió un error al obtener los productos.'], 400);
        }
        return $this->respuesta(400, [], ['Ocurrió un error desconocido.'], 400);
    }

    #[Route('/salesProduct/recientes', name: 'app_salesProduct_recientes_token', defaults: ['id_negocio' => null], methods: ['GET'])]
    #[Route('/salesProduct/recientes/{id_negocio}', name: 'app_salesProduct_recientes', requirements: ['id_negocio' => '\d+'], methods: ['GET'])]
    public function salesProduct_recientes(Request $request, ReportService $report_service, ?int $id_negocio): JsonResponse
    {
        $id_negocio ??= $this->idNegocioUsuarioActual();
        if ($check = $this->negocioPermitido($id_negocio)) {
            return $check;
        }

        $dias = max(1, (int) $request->query->get('dias', 15));

        try {
            $resultado = $report_service->report_salesProduct_recientes($id_negocio, $dias);
            return $this->respuesta(200, $resultado, []);
        } catch (\Throwable $th) {
            return $this->respuesta(500, [], ['Error al obtener los productos vendidos recientemente'], 500);
        }
    }

    #[Route('/incomesExpenses/{month}/{year}', name: 'app_incomes_expenses_token', defaults: ['id_negocio' => null], methods: ['GET'])]
    #[Route('/incomesExpenses/{month}/{year}/{id_negocio}', name: 'app_incomes_expenses', requirements: ['id_negocio' => '\d+'], methods: ['GET'])]
    public function incomes_expenses_report(Request $request, ValidatorInterface $validator, ReportService $report_service, int $month, int $year, ?int $id_negocio): JsonResponse
    {
        $id_negocio ??= $this->idNegocioUsuarioActual();
        if ($check = $this->soloTitular()) {
            return $check;
        }
        if ($check = $this->negocioPermitido($id_negocio)) {
            return $check;
        }

        try {
            $report_incomes_expenses = $report_service->report_incomes_expenses($month, $year, $id_negocio);

            return $this->respuesta(200, $report_incomes_expenses->to_array(), []);
        } catch (\Throwable $th) {
            return $this->respuesta(400, [], ['Ocurrió un error al obtener los productos.'], 400);
        }
        return $this->respuesta(400, [], ['Ocurrió un error desconocido.'], 400);
    }

    /**
     * Balance mes a mes para el gráfico: ?meses=12 (máximo 24). Solo titular.
     */
    #[Route('/balance_meses', name: 'app_report_balance_meses', methods: ['GET'])]
    public function balanceMeses(Request $request, ReportService $report_service): JsonResponse
    {
        if ($check = $this->soloTitular()) {
            return $check;
        }
        $idNegocio = $this->idNegocioUsuarioActual();
        try {
            $hoy = new \DateTimeImmutable('now', new \DateTimeZone('America/Argentina/Buenos_Aires'));
            $meses = $report_service->balanceUltimosMeses($idNegocio, (int) $request->query->get('meses', 12), $hoy);
            return $this->respuesta(200, ['meses' => $meses], []);
        } catch (\Throwable $th) {
            error_log('balance_meses: ' . $th->getMessage());
            return $this->respuesta(400, [], ['No se pudo obtener el balance.'], 400);
        }
    }

    /**
     * ?desde=YYYY-MM-DD&hasta=YYYY-MM-DD (ambos incluidos) => [desde 00:00, día siguiente a hasta 00:00).
     * Sin parámetros válidos devuelve [null, null] (todas las ventas, como antes).
     */
    public static function rangoFechas(Request $request): array
    {
        $desde = (string) $request->query->get('desde', '');
        $hasta = (string) $request->query->get('hasta', '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $desde);
        $h = \DateTimeImmutable::createFromFormat('!Y-m-d', $hasta);
        if (!$d || !$h || $d->format('Y-m-d') !== $desde || $h->format('Y-m-d') !== $hasta || $h < $d) {
            return [null, null];
        }
        return [$d->format('Y-m-d 00:00:00'), $h->modify('+1 day')->format('Y-m-d 00:00:00')];
    }

    /**
     * Números del día para el Inicio (y lo vendido en la semana y el mes). El monto vendido solo lo ve el administrador.
     */
    #[Route('/resumen', name: 'app_report_resumen', methods: ['GET'])]
    public function resumen(ReportService $report_service, ProductsRepository $productos, PreciosService $precios): JsonResponse
    {
        $idNegocio = $this->idNegocioUsuarioActual();
        if ($idNegocio === null) {
            return $this->respuesta(403, [], ['No tiene permisos sobre este negocio.'], 403);
        }
        try {
            $hoy = new \DateTimeImmutable('today', new \DateTimeZone('America/Argentina/Buenos_Aires'));
            $resumen = [
                'sinStock' => $productos->contarSinStock($idNegocio),
                'stockBajo' => $productos->contarStockBajo($idNegocio),
                'productos' => $productos->contarActivos($idNegocio),
            ];
            if ($this->esTitular()) {
                $manana = $hoy->modify('+1 day')->format('Y-m-d 00:00:00');
                $resumen['hoy'] = $report_service->resumenVentas($idNegocio, $hoy->format('Y-m-d 00:00:00'), $manana);
                // Para elegir en la tarjeta del Inicio: esta semana (desde el lunes) y este mes.
                $lunes = $hoy->modify((int) $hoy->format('N') === 1 ? 'today' : 'last monday');
                $resumen['semana'] = $report_service->resumenVentas($idNegocio, $lunes->format('Y-m-d 00:00:00'), $manana);
                $resumen['mes'] = $report_service->resumenVentas($idNegocio, $hoy->format('Y-m-01 00:00:00'), $manana);
                $resumen['preciosDesactualizados'] = $precios->contarPreciosDesactualizados($idNegocio);
            }
            return $this->respuesta(200, $resumen, []);
        } catch (\Throwable $th) {
            error_log('resumen: ' . $th->getMessage());
            return $this->respuesta(400, [], ['No se pudo obtener el resumen.'], 400);
        }
    }

    /**
     * Margen de ganancia: ?desde=YYYY-MM-DD&hasta=YYYY-MM-DD (sin fechas, el mes en curso).
     * Solo el administrador (muestra costos).
     */
    #[Route('/margen', name: 'app_report_margen', methods: ['GET'])]
    public function margen(Request $request, ReportRepository $reportes): JsonResponse
    {
        if ($check = $this->soloTitular()) {
            return $check;
        }
        [$desde, $hasta] = self::rangoFechas($request);
        if ($desde === null) {
            $hoy = new \DateTimeImmutable('today', new \DateTimeZone('America/Argentina/Buenos_Aires'));
            $desde = $hoy->modify('first day of this month')->format('Y-m-d 00:00:00');
            $hasta = $hoy->modify('+1 day')->format('Y-m-d 00:00:00');
        }
        try {
            return $this->respuesta(200, $reportes->margen((int) $this->idNegocioUsuarioActual(), $desde, $hasta), []);
        } catch (\Throwable $th) {
            error_log('margen: ' . $th->getMessage());
            return $this->respuesta(400, [], ['No se pudo calcular el margen.'], 400);
        }
    }
}
