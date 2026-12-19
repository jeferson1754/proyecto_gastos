<?php
header('Content-Type: application/json; charset=utf-8');

$CLAVE_SECRETA = "TU_CLAVE_SECRETA_SUPER_SEGURA"; // Igual a tu WEB_API_KEY

$inputRaw  = file_get_contents('php://input');
$inputJson = json_decode($inputRaw, true) ?: [];

$apikey = $_GET['apikey'] ?? $_POST['apikey'] ?? $inputJson['apikey'] ?? '';
if ($apikey !== $CLAVE_SECRETA) {
    http_response_code(401);
    echo json_encode(["success" => false, "error" => "No autorizado. Clave incorrecta."], JSON_UNESCAPED_UNICODE);
    exit;
}

$nombre = trim($inputJson['nombre'] ?? $_POST['nombre'] ?? $_GET['nombre'] ?? '');
$tipo   = trim($inputJson['tipo'] ?? $_POST['tipo'] ?? $_GET['tipo'] ?? 'Servicio');
$fecha  = trim($inputJson['fecha_inicio'] ?? $_POST['fecha_inicio'] ?? $_GET['fecha_inicio'] ?? date('Y-m-d'));

if ($nombre === '') {
    http_response_code(400);
    echo json_encode(["success" => false, "error" => "Falta el nombre del ítem."], JSON_UNESCAPED_UNICODE);
    exit;
}

include('bd.php');

try {
    if (!isset($pdo)) {
        $pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $user, $password);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $pdo->beginTransaction();

    // 1. Buscar el último registro con ese nombre
    // 1. Buscar el último registro con coincidencia exacta (o que contenga el texto)
    $stmtSel = $pdo->prepare("
        SELECT id, nombre, fecha_inicio, fecha_fin
        FROM gestor_tiempos
        WHERE LOWER(nombre) = LOWER(:nombre)
           OR LOWER(nombre) LIKE CONCAT('%', LOWER(:nombre), '%')
        ORDER BY (LOWER(nombre) = LOWER(:nombre)) DESC, id DESC
        LIMIT 1
    ");
    $stmtSel->execute([':nombre' => $nombre]);
    $ultimo = $stmtSel->fetch(PDO::FETCH_ASSOC);

    // Si encontró un registro existente, usa su nombre oficial para no duplicarlo en MySQL
    $nombre_oficial = $ultimo ? $ultimo['nombre'] : $nombre;

    $accion = "creado";
    $dias_duracion = null;

    // 2. Si existe un ciclo abierto (sin fecha_fin), cerrarlo con la fecha actual
    if ($ultimo && (empty($ultimo['fecha_fin']) || $ultimo['fecha_fin'] === '0000-00-00')) {
        $stmtUpd = $pdo->prepare("
            UPDATE gestor_tiempos
            SET fecha_fin = :fecha
            WHERE id = :id
        ");
        $stmtUpd->execute([
            ':fecha' => $fecha,
            ':id'    => $ultimo['id']
        ]);

        // Calcular cuántos días duró el ciclo anterior
        if (!empty($ultimo['fecha_inicio']) && $ultimo['fecha_inicio'] !== '0000-00-00') {
            $d1 = new DateTime($ultimo['fecha_inicio']);
            $d2 = new DateTime($fecha);
            $dias_duracion = $d1->diff($d2)->days;
        }
        $accion = "reiniciado";
    }

    // 3. Abrir el nuevo ciclo
    $stmtIns = $pdo->prepare("
        INSERT INTO gestor_tiempos (nombre, tipo, fecha_inicio)
        VALUES (:nombre, :tipo, :fecha)
    ");
    $stmtIns->execute([
        ':nombre' => $nombre_oficial,
        ':tipo'   => $tipo,
        ':fecha'  => $fecha
    ]);

    $pdo->commit();

    echo json_encode([
        "success"       => true,
        "ok"            => true,
        "accion"        => $accion,
        "nombre"        => $nombre,
        "tipo"          => $tipo,
        "fecha_inicio"  => $fecha,
        "dias_duracion" => $dias_duracion
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(["success" => false, "error" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}