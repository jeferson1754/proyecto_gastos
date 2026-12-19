<?php
header('Content-Type: application/json; charset=utf-8');

// Cambia esta clave para que sea exactamente igual a tu WEB_API_KEY en Apps Script
$CLAVE_SECRETA = "TU_CLAVE_SECRETA_SUPER_SEGURA";

// Aceptar tanto JSON por POST como parámetros por GET
$inputRaw = file_get_contents('php://input');
$inputJson = json_decode($inputRaw, true) ?: [];

$apikey = $_GET['apikey'] ?? $_POST['apikey'] ?? $inputJson['apikey'] ?? '';
if ($apikey !== $CLAVE_SECRETA) {
    http_response_code(401);
    echo json_encode(["success" => false, "error" => "No autorizado. Clave incorrecta."], JSON_UNESCAPED_UNICODE);
    exit;
}

$id_deudor = (int)($inputJson['id_deudor'] ?? $_POST['id_deudor'] ?? $_GET['id_deudor'] ?? 0);
$valor     = (int)round((float)($inputJson['monto'] ?? $_POST['monto'] ?? $_GET['monto'] ?? 0));

if ($id_deudor <= 0 || $valor <= 0) {
    http_response_code(400);
    echo json_encode(["success" => false, "error" => "ID de deudor o monto inválido."], JSON_UNESCAPED_UNICODE);
    exit;
}

include('bd.php');

try {
    if (!isset($pdo)) {
        $pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $user, $password);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $id_detalle = 1;
    $pdo->beginTransaction();

    // Evitar duplicados en los últimos 10 segundos
    $stmt = $pdo->prepare("
        SELECT ID
        FROM deudas
        WHERE ID_Deudor = :id_deudor
          AND ID_Detalle = :id_detalle
          AND Monto = :valor
          AND Fecha_Deuda >= DATE_SUB(NOW(), INTERVAL 10 SECOND)
        LIMIT 1
    ");
    $stmt->execute([
        ':id_deudor'  => $id_deudor,
        ':id_detalle' => $id_detalle,
        ':valor'      => $valor
    ]);

    if (!$stmt->fetch()) {
        $stmtInsert = $pdo->prepare("
            INSERT INTO deudas (ID_Deudor, ID_Detalle, Monto, Fecha_Deuda)
            VALUES (:id_deudor, :id_detalle, :valor, NOW())
        ");
        $stmtInsert->execute([
            ':id_deudor'  => $id_deudor,
            ':id_detalle' => $id_detalle,
            ':valor'      => $valor
        ]);
    }

    // Actualizar Total_Deuda solo para este deudor
    $stmtUpdate = $pdo->prepare("
        UPDATE deudor
        SET Total_Deuda = (
            SELECT COALESCE(SUM(Monto), 0)
            FROM deudas
            WHERE ID_Deudor = :id_deudor
        )
        WHERE ID = :id_deudor
    ");
    $stmtUpdate->execute([':id_deudor' => $id_deudor]);

    // Obtener nombre y nuevo total actualizado
    $stmtInfo = $pdo->prepare("SELECT Nombre, Total_Deuda FROM deudor WHERE ID = :id_deudor LIMIT 1");
    $stmtInfo->execute([':id_deudor' => $id_deudor]);
    $deudor = $stmtInfo->fetch(PDO::FETCH_ASSOC);

    $pdo->commit();

    echo json_encode([
        "success"     => true,
        "ok"          => true,
        "deudor"      => $deudor['Nombre'] ?? "Deudor",
        "nuevo_total" => (float)($deudor['Total_Deuda'] ?? 0)
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(["success" => false, "error" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}