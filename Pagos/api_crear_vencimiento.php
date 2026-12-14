<?php
header('Content-Type: application/json; charset=utf-8');
include('../bd.php');

$API_KEY_ESPERADA = 'TU_CLAVE_SECRETA_SUPER_SEGURA'; // usa la misma clave de api_vencimientos.php
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true) ?: [];

$apikey = $_GET['apikey'] ?? ($data['apikey'] ?? '');
if ($apikey !== $API_KEY_ESPERADA) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'API Key inválida']);
    exit;
}

$cuenta = trim($data['cuenta'] ?? '');
$valor = intval($data['valor'] ?? 0);
$fechaVenc = trim($data['fecha_vencimiento'] ?? '');

if ($cuenta === '' || $valor <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaVenc)) {
    echo json_encode(['success' => false, 'error' => 'Datos incompletos o formato de fecha inválido']);
    exit;
}

$mesAnio = substr($fechaVenc, 0, 7); // YYYY-MM

try {
    // 1. Buscar la fila existente de esa cuenta en tabla `pagos` (del mismo mes o pendiente)
    $stmtCheck = $conexion->prepare("
        SELECT ID, Valor, Fecha_Vencimiento 
        FROM pagos 
        WHERE LOWER(Cuenta) = LOWER(?) 
          AND (DATE_FORMAT(Fecha_Vencimiento, '%Y-%m') = ? OR LOWER(Estado) != 'pagado')
        ORDER BY (DATE_FORMAT(Fecha_Vencimiento, '%Y-%m') = ?) DESC, Fecha_Vencimiento ASC
        LIMIT 1
    ");
    $stmtCheck->bind_param("sss", $cuenta, $mesAnio, $mesAnio);
    $stmtCheck->execute();
    $resCheck = $stmtCheck->get_result();

    if ($resCheck->num_rows === 0) {
        echo json_encode([
            'success' => false,
            'error' => "No existe una fila previa para '{$cuenta}' en la tabla pagos (no se insertó nada)"
        ]);
        exit;
    }

    $fila = $resCheck->fetch_assoc();
    $idRegistro = intval($fila['ID']);

    // Evitar reescribir si ya tiene exactamente el mismo valor y fecha
    if (intval($fila['Valor']) === $valor && $fila['Fecha_Vencimiento'] === $fechaVenc) {
        echo json_encode([
            'success' => true,
            'duplicada' => true,
            'id' => $idRegistro,
            'mensaje' => 'Ya estaba actualizada con este monto y fecha'
        ]);
        exit;
    }

    // 2. Actualizar únicamente Valor y Fecha_Vencimiento en la fila existente
    $stmtUpdate = $conexion->prepare("
        UPDATE pagos 
        SET Valor = ?, Fecha_Vencimiento = ? 
        WHERE ID = ?
    ");
    $stmtUpdate->bind_param("isi", $valor, $fechaVenc, $idRegistro);
    $stmtUpdate->execute();

    echo json_encode([
        'success' => true,
        'duplicada' => false,
        'actualizada' => true,
        'id' => $idRegistro
    ]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}