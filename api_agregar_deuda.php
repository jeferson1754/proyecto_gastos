<?php
header('Content-Type: application/json; charset=utf-8');
require_once 'bd.php'; // ajusta la ruta si está un nivel arriba: ../bd.php

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true) ?: [];

$apikey = $_GET['apikey'] ?? ($data['apikey'] ?? '');
if ($apikey !== $API_KEY_ESPERADA) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'API Key inválida']);
    exit;
}

$id_deudor = intval($data['id_deudor'] ?? 0);
$valor = intval($data['monto'] ?? 0);

if ($id_deudor <= 0 || $valor <= 0) {
    echo json_encode(['success' => false, 'error' => 'ID de deudor o monto inválido']);
    exit;
}

try {
    $pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $user, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $id_detalle = 1; // Mismo ID fijo que usa tu agregar_deuda.php web

    $pdo->beginTransaction();

    // 1. Verificar duplicados en los últimos 10 segundos
    $stmtCheck = $pdo->prepare("
        SELECT ID FROM deudas
        WHERE ID_Deudor = :id_deudor
          AND ID_Detalle = :id_detalle
          AND Monto = :valor
          AND Fecha_Deuda >= DATE_SUB(NOW(), INTERVAL 10 SECOND)
        LIMIT 1
    ");
    $stmtCheck->execute([
        ':id_deudor' => $id_deudor,
        ':id_detalle' => $id_detalle,
        ':valor' => $valor
    ]);

    if (!$stmtCheck->fetch()) {
        // 2. Insertar en tabla deudas
        $stmtInsert = $pdo->prepare("
            INSERT INTO deudas (ID_Deudor, ID_Detalle, Monto, Fecha_Deuda)
            VALUES (:id_deudor, :id_detalle, :valor, NOW())
        ");
        $stmtInsert->execute([
            ':id_deudor' => $id_deudor,
            ':id_detalle' => $id_detalle,
            ':valor' => $valor
        ]);
    }

    // 3. Recalcular Total_Deuda (igual que tu web)
    $stmtUpdate = $pdo->prepare("
        UPDATE deudor
        SET Total_Deuda = COALESCE((
            SELECT SUM(Monto)
            FROM deudas
            WHERE deudor.ID = deudas.ID_Deudor
        ), 0)
    ");
    $stmtUpdate->execute();

    // 4. Obtener nombre y nuevo saldo total del deudor para responder a Telegram
    $stmtInfo = $pdo->prepare("SELECT nombre, Total_Deuda FROM deudor WHERE ID = :id LIMIT 1");
    $stmtInfo->execute([':id' => $id_deudor]);
    $deudorInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC);

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'deudor' => $deudorInfo['nombre'] ?? 'Deudor',
        'nuevo_total' => intval($deudorInfo['Total_Deuda'] ?? 0)
    ]);
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}