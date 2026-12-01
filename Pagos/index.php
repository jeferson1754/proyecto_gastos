<?php
include('../bd.php');

// Procesar registro de nueva compra compartida en tarjeta de crédito
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nueva_compra_compartida'])) {
    try {
        $persona = trim($_POST['persona'] ?? '');
        $descripcion = trim($_POST['descripcion'] ?? '');
        $fecha_compra = $_POST['fecha_compra'] ?? date('Y-m-d');
        $monto_cuota = (int)preg_replace('/[^0-9]/', '', $_POST['monto_cuota'] ?? '0');
        $aporte_persona = (int)preg_replace('/[^0-9]/', '', $_POST['aporte_persona'] ?? '0');
        $cuotas_totales = (int)($_POST['cuotas_totales'] ?? 1);
        $cuotas_pagadas = (int)($_POST['cuotas_pagadas'] ?? 0);

        if (empty($persona) || empty($descripcion) || $monto_cuota <= 0 || $cuotas_totales <= 0) {
            throw new Exception("Complete todos los campos obligatorios de la compra compartida.");
        }
        if ($aporte_persona > $monto_cuota) {
            throw new Exception("El aporte de la persona no puede ser mayor al valor de la cuota.");
        }

        $aporte_propio = $monto_cuota - $aporte_persona;
        $estado_cc = ($cuotas_pagadas >= $cuotas_totales) ? 'Finalizada' : 'Activa';

        $stmt_ins = $pdo->prepare("
            INSERT INTO compras_compartidas_tc 
            (descripcion, persona, fecha_compra, monto_cuota, aporte_persona, aporte_propio, cuotas_totales, cuotas_pagadas, estado)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt_ins->execute([
            $descripcion,
            $persona,
            $fecha_compra,
            $monto_cuota,
            $aporte_persona,
            $aporte_propio,
            $cuotas_totales,
            $cuotas_pagadas,
            $estado_cc
        ]);

        header("Location: index.php?cc_ok=1");
        exit;
    } catch (Throwable $e) {
        $error_cc = $e->getMessage();
    }
}

// Función para enlaces directos de pago online por servicio
// Función para enlaces directos de pago online por servicio
function obtenerEnlacePagoOnline($cuenta)
{
    $nombre = mb_strtolower(trim($cuenta), 'UTF-8');
    $nombre = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $nombre);

    if (str_contains($nombre, 'luz') || str_contains($nombre, 'enel')) {
        return 'https://eepa.cl/pago-express/';
    }
    if (str_contains($nombre, 'agua')) {
        return 'https://www.aguasandinas.cl/web/aguasandinas/pagar-mi-cuenta';
    }
    if (str_contains($nombre, 'vtr')) {
        return 'https://sucursalvirtual.clarochile.cl/PagoExpress/index';
    }

    return null;
}

// Pagos automáticos vencidos: se registran solos antes de listar
if (isset($pdo)) {
    procesarPagosAutomaticos($pdo);
}

if (isset($_GET['pendientes'])) {
    $where = "WHERE p.Estado = 'Pendiente'";
    $texto_filtro = "Distribución de Gastos (Pendientes)";
} else if (isset($_GET['mesactual'])) {
    $where = "WHERE p.Estado = 'Pendiente' AND MONTH(p.Fecha_Vencimiento) = MONTH(CURRENT_DATE) AND YEAR(p.Fecha_Vencimiento) = YEAR(CURRENT_DATE)";
    $texto_filtro = "Distribución de Gastos (Mes Actual)";
} else {
    $where = "";
    $texto_filtro = "Distribución de Gastos";
}

// Obtener los pagos: los pendientes se ordenan del más próximo al más lejano, y los pagados del más reciente al más antiguo
$stmt = $pdo->query("SELECT 
    p.*,
    DATE_FORMAT(p.Fecha_Pago, '%d/%m/%Y %H:%i') AS Fecha_Pagado, 
    DATE_FORMAT(p.Fecha_Vencimiento, '%d/%m/%Y') AS Fecha_Formateada 
    FROM pagos p 
    LEFT JOIN gastos g ON p.gasto_id = g.ID 
    LEFT JOIN detalle d ON g.ID_Detalle = d.ID 
    $where
    ORDER BY 
        p.Estado DESC, 
        CASE WHEN p.Estado = 'Pendiente' THEN p.Fecha_Vencimiento END ASC,
        p.Fecha_Vencimiento DESC 
    LIMIT 30");

$fecha_actual_formateada = date('d/m/Y');

// Consulta histórica de los últimos 24 meses (solo pagos realizados con fecha válida)
$sql = "
SELECT 
    p.Cuenta AS categoria,
    DATE_FORMAT(p.Fecha_Pago, '%Y-%m') AS mes,
    SUM(p.Valor) AS total_categoria
FROM pagos p
WHERE 
    p.Estado = 'Pagado'
    AND p.Fecha_Pago IS NOT NULL
    AND p.Fecha_Pago > '1000-01-01 00:00:00'
    AND p.Fecha_Pago >= DATE_SUB(CURDATE(), INTERVAL 24 MONTH)
GROUP BY 
    p.Cuenta,
    DATE_FORMAT(p.Fecha_Pago, '%Y-%m')
ORDER BY 
    mes ASC,
    categoria ASC
";

$result = $conexion->query($sql);

$total_historico = [];
$mes_historico = [];

$meses_nombres = [];
$meses = [
    "Enero",
    "Febrero",
    "Marzo",
    "Abril",
    "Mayo",
    "Junio",
    "Julio",
    "Agosto",
    "Septiembre",
    "Octubre",
    "Noviembre",
    "Diciembre"
];

$año_inicio = 2024;
$año_fin = date("Y");

// Crear el array de mapeo dinámicamente incluyendo el año
for ($año = $año_inicio; $año <= $año_fin; $año++) {
    foreach ($meses as $index => $nombre_mes) {
        $mes_numero = str_pad($index + 1, 2, "0", STR_PAD_LEFT); // Formato MM
        $meses_nombres["$año-$mes_numero"] = "$nombre_mes $año";
    }
}

if ($result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $categorias_historico[] = $row['categoria'];
        $mes_historico[] = $row['mes'];
        $total_historico[$row['categoria']][$row['mes']] = $row['total_categoria'];
    }
}

$mes_historico = array_unique($mes_historico);
sort($mes_historico);

$meses_con_nombres = [];
foreach ($mes_historico as $mes) {
    $meses_con_nombres[] = $meses_nombres[$mes] ?? $mes;
}

$meses_json = json_encode($mes_historico);
$meses_nombre = json_encode($meses_con_nombres);
$valores_json = json_encode($total_historico);

$mes_anterior = date('Y-m', strtotime('-1 month'));
$total_pendiente_mes = 0;

// Consulta para el gráfico circular
$sql_grafico = "SELECT Cuenta, SUM(Valor) as total 
                FROM pagos p
                $where
                GROUP BY Cuenta";

$stmt_grafico = $pdo->query($sql_grafico);
$datos_pie = $stmt_grafico->fetchAll(PDO::FETCH_ASSOC);

$pie_data = [];
foreach ($datos_pie as $row) {
    $pie_data[] = [
        'name' => $row['Cuenta'],
        'value' => (int)$row['total']
    ];
}

// Consultar compras compartidas activas en Tarjeta de Crédito
$compras_compartidas = [];
$total_a_cobrar_mes = 0;
$total_aporte_propio_mes = 0;
try {
    $stmt_comp = $pdo->query("SELECT * FROM compras_compartidas_tc WHERE estado = 'Activa' ORDER BY fecha_compra DESC");
    $compras_compartidas = $stmt_comp->fetchAll(PDO::FETCH_ASSOC);
    foreach ($compras_compartidas as $cc) {
        $total_a_cobrar_mes += (int)$cc['aporte_persona'];
        $total_aporte_propio_mes += (int)$cc['aporte_propio'];
    }
} catch (Throwable $e) {
    // Si la tabla aún no se crea, no rompe la carga de la página
}
?>

<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cronología de Pagos</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://fastly.jsdelivr.net/npm/echarts@5/dist/echarts.min.js"></script>
    <script src="//cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --primary-color: #4a90e2;
            --success-color: #2ecc71;
            --warning-color: #f1c40f;
            --danger-color: #e74c3c;
        }

        body {
            background-color: #f8f9fa;
        }

        .page-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 1rem;
        }

        .dashboard-card {
            background: white;
            border-radius: 15px;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            padding: 1rem;
            margin-bottom: 1rem;
        }

        .page-header {
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
        }

        .page-title {
            color: var(--primary-color);
            font-size: 1.5rem;
            font-weight: 600;
            margin: 0;
            width: 100%;
            text-align: center;
        }

        .header-buttons {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 0.75rem;
            width: 100%;
        }

        .btn-action {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
        }

        .mobile-card {
            display: none;
            background: white;
            border-radius: 10px;
            padding: 1rem;
            margin-bottom: 1rem;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .mobile-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 0.5rem;
        }

        .mobile-card-title {
            font-weight: 600;
            font-size: 1.1rem;
            color: var(--primary-color);
        }

        .mobile-card-body {
            display: grid;
            gap: 0.5rem;
        }

        .mobile-card-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem 0;
            border-bottom: 1px solid #eee;
        }

        .mobile-card-label {
            color: #666;
            font-size: 0.9rem;
        }

        .mobile-card-value {
            font-weight: 500;
        }

        .estado-badge {
            padding: 0.5rem 1rem;
            border-radius: 20px;
            font-weight: 500;
            text-transform: uppercase;
            font-size: 0.8rem;
        }

        .estado-pagado {
            background-color: rgba(46, 204, 113, 0.2);
            color: #27ae60;
        }

        .estado-pendiente {
            background-color: rgba(241, 196, 15, 0.2);
            color: #f39c12;
        }

        .comprobante-link {
            display: inline-flex;
            align-items: center;
            padding: 0.5rem 1rem;
            border-radius: 6px;
            background-color: rgba(74, 144, 226, 0.1);
            color: var(--primary-color);
            text-decoration: none;
            transition: all 0.3s ease;
        }

        .desktop-table {
            display: table;
            width: 100%;
        }

        @media (max-width: 768px) {
            .page-container {
                padding: 0.5rem;
            }

            .dashboard-card {
                padding: 0.75rem;
                margin: 0.5rem;
            }

            .desktop-table {
                display: none;
            }

            .mobile-card {
                display: block;
            }

            .btn-action {
                padding: 0.4rem 0.8rem;
                font-size: 0.9rem;
            }

            .page-title {
                font-size: 1.3rem;
            }

            .comprobante-link {
                padding: 0.4rem 0.8rem;
                font-size: 0.9rem;
            }

            .estado-badge {
                padding: 0.3rem 0.8rem;
                font-size: 0.75rem;
            }
        }

        @media (max-width: 576px) {
            .header-buttons {
                grid-template-columns: 1fr;
            }

            .btn-action {
                width: 100%;
            }
        }

        .btn-action i {
            margin-right: 0.5rem;
        }
    </style>
</head>

<body>
    <div class="page-container">
        <div class="dashboard-card">
            <form method="GET">
                <div class="page-header">
                    <h1 class="page-title">
                        <i class="fas fa-history me-2"></i>Cronología de Pagos
                    </h1>

                    <div class="header-buttons">
                        <a href="../" class="btn btn-secondary btn-action">
                            <i class="fas fa-arrow-left me-2"></i>Volver
                        </a>
                        <a href="./cuenta_pagada.php" class="btn btn-success btn-action">
                            <i class="fas fa-plus me-2"></i>Agregar Pago
                        </a>
                        <button class="btn btn-warning btn-action" type="submit" name="pendientes">
                            <i class="fas fa-exclamation-circle me-2"></i>Cuentas Pendientes
                        </button>
                        <button class="btn btn-danger btn-action" type="submit" name="mesactual">
                            <i class="fas fa-calendar-times me-2"></i>Pendientes Este Mes
                        </button>
                    </div>
                </div>
            </form>

            <?php if (isset($_GET['cc_ok'])): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="fas fa-check-circle me-2"></i>Compra compartida registrada correctamente.
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (!empty($error_cc)): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-triangle me-2"></i><?= htmlspecialchars($error_cc) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="card mb-4" style="border: none !important;">
                <div class="card-header bg-white">
                    <ul class="nav nav-tabs card-header-tabs" id="myTab" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" id="historico-tab" data-bs-toggle="tab" data-bs-target="#historico" type="button" role="tab">
                                <i class="fas fa-chart-line me-2"></i>Histórico
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="distribucion-tab" data-bs-toggle="tab" data-bs-target="#distribucion" type="button" role="tab">
                                <i class="fas fa-chart-pie me-2"></i><?= $texto_filtro ?>
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="compartidas-tab" data-bs-toggle="tab" data-bs-target="#compartidas" type="button" role="tab">
                                <i class="fas fa-users me-2"></i>Compras Compartidas
                                <?php if (!empty($compras_compartidas)): ?>
                                    <span class="badge bg-info text-dark ms-1"><?= count($compras_compartidas) ?></span>
                                <?php endif; ?>
                            </button>
                        </li>
                    </ul>
                </div>
                <div class="card-body">
                    <div class="tab-content" id="myTabContent">
                        <!-- Pestaña 1: Histórico -->
                        <div class="tab-pane fade show active" id="historico" role="tabpanel">
                            <div id="chart-container" style="width: 100%; height: 400px;"></div>
                        </div>

                        <!-- Pestaña 2: Distribución de Gastos -->
                        <div class="tab-pane fade" id="distribucion" role="tabpanel">
                            <div id="pieChartGastos" style="width: 100%; height: 400px;"></div>
                        </div>

                        <!-- Pestaña 3: Compras Compartidas -->
                        <div class="tab-pane fade" id="compartidas" role="tabpanel">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h6 class="mb-0 text-primary fw-bold">
                                    <i class="fas fa-credit-card me-2"></i>Detalle de Cuotas Prestadas (Tarjeta de Crédito)
                                </h6>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#modalNuevaCompartida">
                                    <i class="fas fa-plus me-1"></i>Agregar Compra Compartida
                                </button>
                            </div>

                            <?php if (!empty($compras_compartidas)): ?>
                                <div class="row g-2 mb-3">
                                    <div class="col-md-4">
                                        <div class="p-2 bg-light rounded border">
                                            <small class="text-muted d-block">Total Cuotas del Mes</small>
                                            <strong>$<?= number_format($total_a_cobrar_mes + $total_aporte_propio_mes, 0, '', '.') ?></strong>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="p-2 bg-success bg-opacity-10 rounded border border-success border-opacity-25">
                                            <small class="text-success d-block">Te deben transferir este mes</small>
                                            <strong class="text-success">$<?= number_format($total_a_cobrar_mes, 0, '', '.') ?></strong>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="p-2 bg-warning bg-opacity-10 rounded border border-warning border-opacity-25">
                                            <small class="text-dark d-block">Tu parte este mes</small>
                                            <strong>$<?= number_format($total_aporte_propio_mes, 0, '', '.') ?></strong>
                                        </div>
                                    </div>
                                </div>

                                <div class="table-responsive">
                                    <table class="table table-sm table-hover align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Persona / Detalle</th>
                                                <th>Fecha Compra</th>
                                                <th>Progreso</th>
                                                <th>Cuota Total</th>
                                                <th>Te pagan</th>
                                                <th>Pagas tú</th>
                                                <th>Restante Persona</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($compras_compartidas as $cc):
                                                $cuotas_restantes = $cc['cuotas_totales'] - $cc['cuotas_pagadas'];
                                                $deuda_restante_persona = $cuotas_restantes * $cc['aporte_persona'];
                                            ?>
                                                <tr>
                                                    <td>
                                                        <strong><?= htmlspecialchars($cc['persona']) ?></strong>
                                                        <span class="text-muted small d-block"><?= htmlspecialchars($cc['descripcion']) ?></span>
                                                    </td>
                                                    <td><?= date('d/m/Y', strtotime($cc['fecha_compra'])) ?></td>
                                                    <td>
                                                        <span class="badge bg-info text-dark">
                                                            <?= $cc['cuotas_pagadas'] ?> / <?= $cc['cuotas_totales'] ?> cuotas
                                                        </span>
                                                    </td>
                                                    <td>$<?= number_format($cc['monto_cuota'], 0, '', '.') ?></td>
                                                    <td class="text-success fw-bold">$<?= number_format($cc['aporte_persona'], 0, '', '.') ?></td>
                                                    <td>$<?= number_format($cc['aporte_propio'], 0, '', '.') ?></td>
                                                    <td class="text-muted">$<?= number_format($deuda_restante_persona, 0, '', '.') ?> (<?= $cuotas_restantes ?> cuotas)</td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4 text-muted">
                                    <i class="fas fa-handshake fa-2x mb-2 opacity-50"></i>
                                    <p class="mb-0">No hay compras compartidas en cuotas activas actualmente.</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>


            <!-- Tabla para desktop -->
            <div class="table-responsive desktop-table">
                <table class="table">
                    <thead>
                        <tr>
                            <th><i class="fas fa-file-invoice-dollar me-2"></i>Gasto</th>
                            <th><i class="fas fa-dollar-sign me-2"></i>Valor</th>
                            <th><i class="fas fa-user me-2"></i>Quién Paga</th>
                            <th><i class="fas fa-info-circle me-2"></i>Estado</th>
                            <th><i class="fas fa-file-alt me-2"></i>Comprobante</th>
                            <th><i class="fas fa-hourglass-half me-2"></i>Fecha Venc.</th>
                            <th><i class="fas fa-money-check-alt me-2"></i>Fecha Pago</th>
                            <th><i class="fas fa-cog me-2"></i>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $pagos_array = $stmt->fetchAll();

                        $valores_referencia = [];
                        $referencia_query = $pdo->query("SELECT Cuenta, Valor FROM pagos WHERE Estado = 'Pagado' ORDER BY estado DESC, CASE WHEN estado = 'Pendiente' THEN Fecha_Vencimiento END ASC, Fecha_Vencimiento DESC;
                        ");
                        while ($ref = $referencia_query->fetch()) {
                            if (!isset($valores_referencia[$ref['Cuenta']])) {
                                $valores_referencia[$ref['Cuenta']] = (float)$ref['Valor'];
                            }
                        }

                        $total_pendiente_mes = 0;
                        $ya_mostrado = [];
                        $fecha_hoy = new DateTime();

                        foreach ($pagos_array as $pago):
                            $cuenta = $pago['Cuenta'];
                            $valor_actual = (float)$pago['Valor'];
                            $flechita = '';
                            $flechita_class = '';

                            // --- LÓGICA DE LA FLECHA ---
                            if ($pago['Estado'] === 'Pendiente') {
                                if (isset($valores_referencia[$cuenta])) {
                                    $valor_anterior = $valores_referencia[$cuenta];

                                    if ($valor_actual > $valor_anterior) {
                                        // Subió: Flecha hacia arriba, color rojo (alerta de gasto)
                                        $flechita = '<i class="fas fa-arrow-up small"></i>';
                                        $flechita_class = 'text-danger';
                                        $texto_flechita = 'Aumentó respecto al mes anterior';
                                    } elseif ($valor_actual < $valor_anterior) {
                                        // Bajó: Flecha hacia abajo, color verde (ahorro)
                                        $flechita = '<i class="fas fa-arrow-down small"></i>';
                                        $flechita_class = 'text-success';
                                        $texto_flechita = 'Disminuyó respecto al mes anterior';
                                    } else {
                                        // Se mantuvo igual: Guion sutil
                                        $flechita = '<i class="fas fa-minus small" style="font-size: 0.7rem;"></i>';
                                        $flechita_class = 'text-muted';
                                        $texto_flechita = 'Se mantuvo igual respecto al mes anterior';
                                    }
                                }
                            }

                            $fecha_obj = DateTime::createFromFormat('d/m/Y', $pago['Fecha_Formateada']);
                            if (
                                $pago['Estado'] === 'Pendiente' &&
                                $fecha_obj->format('m') === $current_month &&
                                $fecha_obj->format('Y') === $current_year
                            ) {
                                $total_pendiente_mes += (float)$pago['Valor'];
                            }

                            $config = obtenerConfiguracionGasto($pago);
                            $url_pago = obtenerEnlacePagoOnline($pago['Cuenta']);
                        ?>
                            <tr>
                                <td>
                                    <?php if ($url_pago): ?>
                                        <a href="<?= htmlspecialchars($url_pago) ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-decoration-none fw-semibold"
                                            title="Ir a pagar online en sitio oficial">
                                            <?= htmlspecialchars($pago['Cuenta']) ?> <i class="fas fa-external-link-alt small ms-1"></i>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($pago['Cuenta']) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="valor-cell" title="<?= $config['texto'] ?>">
                                    <?php if ($flechita): ?>
                                        <strong>$<?= number_format($pago['Valor'], 0, '', '.') ?></strong>
                                        <span class="<?= $flechita_class ?> ms-1">
                                            <?= $flechita ?>
                                        </span>
                                    <?php else: ?>
                                        $<?= number_format($pago['Valor'], 0, '', '.') ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($pago['quien_paga']) ?></td>
                                <td class="py-2">
                                    <span class="badge <?= $config['class'] ?> px-3 py-2 rounded-pill">
                                        <?= $config['icon'] ?> <?= $config['texto'] ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (empty($pago['comprobante'])): ?>
                                        <span class="text-muted small">Sin Comprobante</span>
                                    <?php else: ?>
                                        <a class="btn btn-link btn-sm" href="<?= $pago['comprobante'] ?>" target="_blank">
                                            <i class="fas fa-external-link-alt"></i> Ver
                                        </a>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span style="color: <?= $config['color_fecha'] ?>; font-weight: 500;" title="Quedan <?= $config['dias_restantes'] ?> días">
                                        <?= $pago['Fecha_Formateada'] ?>
                                    </span>
                                </td>
                                <td><?= ($pago['Fecha_Pagado'] && $pago['Fecha_Pagado'] != '00/00/0000 00:00') ? $pago['Fecha_Pagado'] : '<span class="text-muted">-</span>' ?></td>
                                <td>
                                    <a href="./cuenta_editar.php?id=<?= $pago['ID'] ?>" class="btn btn-warning btn-sm">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <?php if ($pago['Estado'] == 'Pendiente' && empty($pago['Automatico'])): ?>
                                        <button type="button"
                                            class="btn btn-sm btn-success btn-pagar-rapido"
                                            data-id="<?= $pago['ID'] ?>"
                                            data-monto="<?= number_format($pago['Valor'], 0, '', '.') ?>"
                                            data-vencimiento="<?= $pago['Fecha_Formateada'] ?>"
                                            data-cuenta="<?= htmlspecialchars($pago['Cuenta']) ?>">
                                            <i class="fas fa-check-circle"></i> Pagar
                                        </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php
                        $nombreMes = $meses[date('n') - 1];
                        if (isset($_GET['pendientes']) || isset($_GET['mesactual'])):
                            if ($total_pendiente_mes > 0): ?>
                                <div class="alert alert-warning d-flex justify-content-between align-items-center shadow-sm mb-4">
                                    <div>
                                        <i class="fas fa-exclamation-triangle me-2"></i>
                                        <strong>Total Pendiente (<?= $nombreMes ?>):</strong>
                                    </div>
                                    <div class="h4 mb-0">
                                        $<?= number_format($total_pendiente_mes, 0, '', '.') ?>
                                    </div>
                                </div>
                        <?php
                            endif;
                        endif;
                        ?>
                    </tbody>
                </table>
            </div>

            <!-- Tarjetas para móvil -->
            <?php
            $stmt->execute();
            while ($pago = $stmt->fetch()):
                $estadoClass = strtolower($pago['Estado']) == 'pagado' ? 'estado-pagado' : 'estado-pendiente';
                $fecha_actual = DateTime::createFromFormat('d/m/Y', $fecha_actual_formateada);
                $fecha_pago   = DateTime::createFromFormat('d/m/Y', $pago['Fecha_Formateada']);
                $dias_restantes = (int)$fecha_actual->diff($fecha_pago)->format('%r%a');
                $config = obtenerConfiguracionGasto($pago);
                $url_pago = obtenerEnlacePagoOnline($pago['Cuenta']);
            ?>
                <div class="mobile-card">
                    <div class="mobile-card-header d-flex justify-content-between align-items-center">
                        <div class="mobile-card-title d-flex align-items-center gap-2">
                            <?php
                            switch ($pago['Cuenta']) {
                                case 'Luz':
                                    echo '<i class="fas fa-lightbulb text-warning"></i>';
                                    break;
                                case 'Agua':
                                    echo '<i class="fas fa-tint text-info"></i>';
                                    break;
                                case 'VTR':
                                    echo '<i class="fas fa-wifi text-primary"></i>';
                                    break;
                                case 'Plan Celular':
                                    echo '<i class="fas fa-mobile-alt text-secondary"></i>';
                                    break;
                                default:
                                    echo '<i class="fas fa-receipt text-muted"></i>';
                                    break;
                            }
                            ?>
                            <?php if ($url_pago): ?>
                                <a href="<?= htmlspecialchars($url_pago) ?>"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="text-decoration-none text-primary">
                                    <?= htmlspecialchars($pago['Cuenta']) ?> <i class="fas fa-external-link-alt small ms-1"></i>
                                </a>
                            <?php else: ?>
                                <span><?= htmlspecialchars($pago['Cuenta']) ?></span>
                            <?php endif; ?>
                        </div>

                        <span class="badge estado-badge <?php echo $config['class']; ?>">
                            <?php echo $config['icon'] . ' ' . $config['texto']; ?>
                        </span>
                    </div>

                    <div class="mobile-card-body">
                        <div class="mobile-card-item">
                            <span class="mobile-card-label"><i class="fas fa-dollar-sign me-2"></i>Valor</span>
                            <span class="mobile-card-value">$<?php echo number_format($pago['Valor'], 0, '', '.'); ?></span>
                        </div>
                        <div class="mobile-card-item">
                            <span class="mobile-card-label"><i class="fas fa-user me-2"></i>Pagador</span>
                            <span class="mobile-card-value"><?php echo $pago['quien_paga']; ?></span>
                        </div>
                        <div class="mobile-card-item">
                            <span class="mobile-card-label">
                                <i class="fas fa-hourglass-half me-2"></i>Fecha venc.
                            </span>
                            <span class="mobile-card-value">
                                <?php
                                $config = obtenerConfiguracionGasto($pago);
                                echo "<span style='color:{$config['color_fecha']}; font-weight:500;' title='Quedan {$dias_restantes} días'>{$pago['Fecha_Formateada']}</span>";
                                ?>
                            </span>
                        </div>
                        <div class="mobile-card-item">
                            <span class="mobile-card-label"><i class="fas fa-money-check-alt me-2"></i>Fecha Pago</span>
                            <span class="mobile-card-value">
                                <?= ($pago['Fecha_Pagado'] && $pago['Fecha_Pagado'] != '00/00/0000 00:00') ? $pago['Fecha_Pagado'] : '<span class="text-muted">-</span>' ?>
                            </span>
                        </div>
                        <div class="mobile-card-item">
                            <span class="mobile-card-label"><i class="fas fa-file-alt me-2"></i>Comprobante</span>
                            <?php if ($pago['comprobante'] == NULL): ?>
                                <span class="sin-comprobante">Sin Comprobante</span>
                            <?php else: ?>
                                <a class="comprobante-link" href="<?php echo $pago['comprobante']; ?>" target="_blank">
                                    <i class="fas fa-external-link-alt me-2"></i>Ver
                                </a>
                            <?php endif; ?>
                        </div>
                        <div class="mobile-card-item" style="border-bottom: none; justify-content: center;">
                            <a href="./cuenta_editar.php?id=<?php echo $pago['ID']; ?>" class="btn btn-warning btn-sm">
                                <i class="fas fa-edit me-1"></i>Editar
                            </a>
                            <?php if ($pago['Estado'] == 'Pendiente' && empty($pago['Automatico'])): ?>
                                <button type="button"
                                    class="btn btn-sm btn-success btn-pagar-rapido ms-2"
                                    data-id="<?= $pago['ID'] ?>"
                                    data-monto="<?= number_format($pago['Valor'], 0, '', '.') ?>"
                                    data-vencimiento="<?= $pago['Fecha_Formateada'] ?>"
                                    data-cuenta="<?= htmlspecialchars($pago['Cuenta']) ?>">
                                    <i class="fas fa-check-circle"></i> Pagar
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endwhile; ?>
        </div>
    </div>

    <!-- Modal Nueva Compra Compartida TC -->
    <div class="modal fade" id="modalNuevaCompartida" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" class="modal-content">
                <input type="hidden" name="nueva_compra_compartida" value="1">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-credit-card me-2 text-primary"></i>Nueva Compra Compartida TC</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Persona a quien prestaste la tarjeta</label>
                        <input type="text" name="persona" class="form-control" placeholder="Ej: Padre" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Descripción de la compra</label>
                        <input type="text" name="descripcion" class="form-control" placeholder="Ej: Televisor / Repuesto" required>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Fecha de Compra</label>
                            <input type="date" name="fecha_compra" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label fw-bold">Valor Cuota Total ($)</label>
                            <input type="number" name="monto_cuota" class="form-control" placeholder="56994" min="1" required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Paga la Persona ($)</label>
                            <input type="number" name="aporte_persona" class="form-control" placeholder="35000" min="0" required>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Cuotas Totales</label>
                            <input type="number" name="cuotas_totales" class="form-control" value="6" min="1" max="60" required>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label fw-bold">Cuotas Pagadas</label>
                            <input type="number" name="cuotas_pagadas" class="form-control" value="0" min="0" max="60" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Guardar Compra</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.6/dist/umd/popper.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.min.js"></script>

    <script>
        (function() {
            var dom = document.getElementById('chart-container');
            var myChart = echarts.init(dom, null, {
                renderer: 'canvas',
                useDirtyRect: false
            });

            const meses = <?php echo $meses_json; ?>;
            const name = <?php echo $meses_nombre; ?>;
            const valores = <?php echo $valores_json; ?>;

            var series = Object.keys(valores).map(function(categoria) {
                var data = meses.map(function(mes) {
                    return valores[categoria][mes] || 0;
                });
                return {
                    name: categoria,
                    type: 'line',
                    stack: null,
                    data: data
                };
            });

            var option = {
                tooltip: {
                    trigger: 'axis',
                    valueFormatter: function(value) {
                        return '$' + Number(value).toLocaleString('es-CL');
                    }
                },
                legend: {
                    top: '-1%'
                },
                grid: {
                    left: '3%',
                    right: '8%',
                    bottom: '1%',
                    containLabel: true
                },
                toolbox: {
                    feature: {
                        magicType: {
                            show: true,
                            type: ['line', 'bar']
                        }
                    }
                },
                xAxis: {
                    type: 'category',
                    boundaryGap: false,
                    data: name
                },
                yAxis: {
                    type: 'value'
                },
                series: series
            };

            myChart.setOption(option);
            window.addEventListener('resize', myChart.resize);
        })();
    </script>
    <script>
        (function() {
            var chartDom = document.getElementById('pieChartGastos');
            var myChart = echarts.init(chartDom);
            var option;

            option = {
                tooltip: {
                    trigger: 'item',
                    formatter: function(params) {
                        let valorFormateado = '$' + params.value.toLocaleString('es-CL');
                        return `${params.name}: <strong>${valorFormateado}</strong> (${params.percent}%)`;
                    }
                },
                legend: {
                    top: '-1%'
                },
                series: [{
                    name: 'Gastos',
                    type: 'pie',
                    radius: ['40%', '70%'],
                    avoidLabelOverlap: false,
                    itemStyle: {
                        borderRadius: 10,
                        borderColor: '#fff',
                        borderWidth: 2
                    },
                    label: {
                        show: false,
                        position: 'center'
                    },
                    emphasis: {
                        label: {
                            show: true,
                            fontSize: '18',
                            fontWeight: 'bold'
                        }
                    },
                    labelLine: {
                        show: false
                    },
                    data: <?php echo json_encode($pie_data); ?>
                }],
                color: ['#5470c6', '#91cc75', '#fac858', '#ee6666', '#73c0de', '#3ba272', '#fc8452', '#9a60b4']
            };

            myChart.setOption(option);

            window.addEventListener('resize', function() {
                myChart.resize();
            });
        })();
    </script>
    <script>
        document.querySelectorAll('button[data-bs-toggle="tab"]').forEach(tabEl => {
            tabEl.addEventListener('shown.bs.tab', function(event) {
                var chartHistorico = echarts.getInstanceByDom(document.getElementById('chart-container'));
                var chartPie = echarts.getInstanceByDom(document.getElementById('pieChartGastos'));

                if (chartHistorico) chartHistorico.resize();
                if (chartPie) chartPie.resize();
            });
        });

        document.addEventListener('click', function(e) {
            if (e.target.closest('.btn-pagar-rapido')) {
                const btn = e.target.closest('.btn-pagar-rapido');
                const id = btn.dataset.id;
                const monto = btn.dataset.monto;
                const vencimiento = btn.dataset.vencimiento;
                const cuenta = btn.dataset.cuenta;
                const esTarjeta = cuenta.normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase() === 'tarjeta de credito';
                const opcionCredito = esTarjeta ? '' : '<option value="credito">Tarjeta de Crédito</option>';

                Swal.fire({
                    title: '¿Confirmar Pago?',
                    html: `
                <div class="text-start mt-3">
                    <p><strong>Cuenta:</strong> ${cuenta}</p>
                    <p><strong>Monto:</strong> $${monto}</p>
                    <p><strong>Vencimiento:</strong> ${vencimiento}</p>
                    <hr>
                    <label class="form-label">Método de Pago:</label>
                    <select id="swal-metodo" class="form-select">
                        <option value="debito">Débito / Efectivo</option>
                        ${opcionCredito}
                    </select>
                </div>
            `,
                    icon: 'info',
                    showCancelButton: true,
                    confirmButtonColor: '#28a745',
                    cancelButtonColor: '#6c757d',
                    confirmButtonText: 'Sí, marcar como pagado',
                    cancelButtonText: 'Cancelar',
                    preConfirm: () => {
                        return document.getElementById('swal-metodo').value;
                    }
                }).then((result) => {
                    if (result.isConfirmed) {
                        procesarPagoRapido(id, result.value);
                    }
                });
            }
        });

        function procesarPagoRapido(id, metodo) {
            const formData = new FormData();
            formData.append('id', id);
            formData.append('metodo_pago', metodo);

            fetch('procesar_pago_rapido.php', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        Swal.fire('¡Pagado!', data.message, 'success').then(() => {
                            location.reload();
                        });
                    } else {
                        Swal.fire('Error', data.message, 'error');
                    }
                });
        }
    </script>
</body>

</html>