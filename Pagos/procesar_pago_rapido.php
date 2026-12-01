<?php
include('../bd.php');
header('Content-Type: application/json');

try {
    $id = $_POST['id'] ?? null;
    $metodo_pago = $_POST['metodo_pago'] ?? 'debito';

    if (empty($id)) throw new Exception("ID de pago no proporcionado.");

    $stmt = $pdo->prepare("SELECT * FROM pagos WHERE ID = ?");
    $stmt->execute([$id]);
    $pago = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pago) throw new Exception("Pago no encontrado.");

    $fecha_pago = $fecha_actual_hora_actual ?? date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    $mensaje = registrarPagoCuenta($pdo, $pago, $metodo_pago, $fecha_pago);

    // Si la cuenta pagada es la Tarjeta de Crédito, avanzar cuotas compartidas y sumarlas al siguiente ciclo
    if (function_exists('esCuentaTarjeta') && esCuentaTarjeta($pago['Cuenta'])) {
        $stmt_comp = $pdo->query("SELECT * FROM compras_compartidas_tc WHERE estado = 'Activa'");
        $activas = $stmt_comp->fetchAll(PDO::FETCH_ASSOC);
        $monto_proximo_ciclo = 0;

        foreach ($activas as $compra) {
            $nuevas_pagadas = (int)$compra['cuotas_pagadas'] + 1;
            $totales = (int)$compra['cuotas_totales'];

            if ($nuevas_pagadas >= $totales) {
                $upd = $pdo->prepare("UPDATE compras_compartidas_tc SET cuotas_pagadas = ?, estado = 'Finalizada' WHERE ID = ?");
                $upd->execute([$totales, $compra['ID']]);
            } else {
                $upd = $pdo->prepare("UPDATE compras_compartidas_tc SET cuotas_pagadas = ? WHERE ID = ?");
                $upd->execute([$nuevas_pagadas, $compra['ID']]);
                $monto_proximo_ciclo += (int)$compra['monto_cuota'];
            }
        }

        if ($monto_proximo_ciclo > 0) {
            $stmt_tc = $pdo->prepare("
                UPDATE pagos 
                SET Valor = Valor + ? 
                WHERE Cuenta = ? AND Estado = 'Pendiente' 
                ORDER BY Fecha_Vencimiento ASC LIMIT 1
            ");
            $stmt_tc->execute([$monto_proximo_ciclo, $pago['Cuenta']]);
        }
    }

    $pdo->commit();

    echo json_encode(['success' => true, 'message' => $mensaje]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}