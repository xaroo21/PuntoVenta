<?php
require_once "conexion.php";

$mensaje = "";
$error = "";

// Buscar si hay una caja abierta actualmente
$sqlAbierta = "SELECT * FROM cortes_caja WHERE estado = 'Abierta' ORDER BY id_corte DESC LIMIT 1";
$resAbierta = $conexion->query($sqlAbierta);
$cajaActual = ($resAbierta && $resAbierta->num_rows > 0) ? $resAbierta->fetch_assoc() : null;

// 1. ABRIR CAJA
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["accion"]) && $_POST["accion"] === "abrir") {
    if ($cajaActual) {
        $error = "Ya existe una caja abierta (Turno #" . $cajaActual["id_corte"] . "). Ciérrala antes de abrir otra.";
    } else {
        $montoInicial = floatval($_POST["monto_inicial"]);
        if ($montoInicial < 0) {
            $error = "El monto inicial no puede ser negativo.";
        } else {
            $stmt = $conexion->prepare("INSERT INTO cortes_caja (monto_inicial, estado) VALUES (?, 'Abierta')");
            $stmt->bind_param("d", $montoInicial);
            if ($stmt->execute()) {
                header("Location: caja.php?msg=abierta");
                exit;
            } else {
                $error = "Error al abrir caja: " . $conexion->error;
            }
            $stmt->close();
        }
    }
}

// 2. CERRAR CAJA (CORTE)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["accion"]) && $_POST["accion"] === "cerrar") {
    if (!$cajaActual) {
        $error = "No hay ninguna caja abierta para cerrar.";
    } else {
        $idCorte = intval($cajaActual["id_corte"]);
        $montoInicial = floatval($cajaActual["monto_inicial"]);
        $montoReal = floatval($_POST["monto_real"]);

        if ($montoReal < 0) {
            $error = "El monto real contado no puede ser negativo.";
        } else {
            // Calcular ventas en Efectivo y Transferencia del turno actual
            $ventasEfectivo = 0.00;
            $ventasTransferencia = 0.00;

            $stmtVentas = $conexion->prepare("
                SELECT metodo_pago, COALESCE(SUM(total), 0) AS suma_total
                FROM ventas
                WHERE id_corte = ?
                GROUP BY metodo_pago
            ");
            $stmtVentas->bind_param("i", $idCorte);
            $stmtVentas->execute();
            $resVentas = $stmtVentas->get_result();

            while ($fila = $resVentas->fetch_assoc()) {
                if ($fila["metodo_pago"] === "Efectivo") {
                    $ventasEfectivo = floatval($fila["suma_total"]);
                } elseif ($fila["metodo_pago"] === "Transferencia") {
                    $ventasTransferencia = floatval($fila["suma_total"]);
                }
            }
            $stmtVentas->close();

            $montoEsperado = $montoInicial + $ventasEfectivo;
            $diferencia = $montoReal - $montoEsperado;

            $stmtCerrar = $conexion->prepare("
                UPDATE cortes_caja
                SET fecha_cierre = NOW(),
                    ventas_efectivo = ?,
                    ventas_transferencia = ?,
                    monto_esperado = ?,
                    monto_real = ?,
                    diferencia = ?,
                    estado = 'Cerrada'
                WHERE id_corte = ?
            ");
            $stmtCerrar->bind_param(
                "dddddi",
                $ventasEfectivo,
                $ventasTransferencia,
                $montoEsperado,
                $montoReal,
                $diferencia,
                $idCorte
            );

            if ($stmtCerrar->execute()) {
                header("Location: caja.php?msg=cerrada&id=" . $idCorte);
                exit;
            } else {
                $error = "Error al cerrar caja: " . $conexion->error;
            }
            $stmtCerrar->close();
        }
    }
}

// Volver a consultar caja abierta por si hubo cambios
$resAbierta = $conexion->query($sqlAbierta);
$cajaActual = ($resAbierta && $resAbierta->num_rows > 0) ? $resAbierta->fetch_assoc() : null;

// Si hay caja abierta, calcular totales parciales para mostrarlos en pantalla
$totalesTurno = ["Efectivo" => 0.00, "Transferencia" => 0.00];
if ($cajaActual) {
    $idActual = intval($cajaActual["id_corte"]);
    $stmtParcial = $conexion->prepare("
        SELECT metodo_pago, COALESCE(SUM(total), 0) AS suma_total
        FROM ventas
        WHERE id_corte = ?
        GROUP BY metodo_pago
    ");
    $stmtParcial->bind_param("i", $idActual);
    $stmtParcial->execute();
    $resParcial = $stmtParcial->get_result();
    while ($row = $resParcial->fetch_assoc()) {
        if (isset($totalesTurno[$row["metodo_pago"]])) {
            $totalesTurno[$row["metodo_pago"]] = floatval($row["suma_total"]);
        }
    }
    $stmtParcial->close();
}

// Mensajes por redirección
if (isset($_GET["msg"])) {
    if ($_GET["msg"] === "abierta") {
        $mensaje = "Caja abierta correctamente.";
    } elseif ($_GET["msg"] === "cerrada") {
        $mensaje = "Corte de caja realizado y turno cerrado.";
    }
}

// Historial de últimos cortes cerrados
$historial = $conexion->query("SELECT * FROM cortes_caja WHERE estado = 'Cerrada' ORDER BY id_corte DESC LIMIT 10");
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Caja - Apertura y Corte</title>
    <link rel="stylesheet" href="css/estilos.css">
</head>
<body>

    <h1>Control de Caja (Apertura y Corte)</h1>
    <p><a href="index.php">← Volver al inicio</a> | <a href="cobrar.php">Ir a cobrar</a> | <a href="inventario.php">Inventario</a></p>

    <?php if ($mensaje): ?>
        <p><strong><?= htmlspecialchars($mensaje) ?></strong></p>
    <?php endif; ?>

    <?php if ($error): ?>
        <p style="color: red;"><strong><?= htmlspecialchars($error) ?></strong></p>
    <?php endif; ?>

    <hr>

    <?php if (!$cajaActual): ?>
        <h2>Abrir Caja</h2>
        <form method="POST" action="caja.php">
            <input type="hidden" name="accion" value="abrir">
            <label for="monto_inicial">Monto inicial en efectivo ($):</label>
            <input type="number" step="0.01" min="0" name="monto_inicial" id="monto_inicial" required>
            <button type="submit">Abrir Caja</button>
        </form>
    <?php else: ?>
        <?php
            $esperadoActual = floatval($cajaActual["monto_inicial"]) + $totalesTurno["Efectivo"];
        ?>
        <h2>Turno Abierto #<?= $cajaActual["id_corte"] ?></h2>
        <ul>
            <li><strong>Fecha de apertura:</strong> <?= $cajaActual["fecha_apertura"] ?></li>
            <li><strong>Monto inicial:</strong> $<?= number_format($cajaActual["monto_inicial"], 2) ?></li>
            <li><strong>Ventas en Efectivo:</strong> $<?= number_format($totalesTurno["Efectivo"], 2) ?></li>
            <li><strong>Ventas en Transferencia:</strong> $<?= number_format($totalesTurno["Transferencia"], 2) ?></li>
            <li><strong>Efectivo esperado en caja:</strong> $<?= number_format($esperadoActual, 2) ?></li>
        </ul>

        <h3>Realizar Corte de Caja</h3>
        <form method="POST" action="caja.php">
            <input type="hidden" name="accion" value="cerrar">
            <label for="monto_real">Efectivo real contado en caja ($):</label>
            <input type="number" step="0.01" min="0" name="monto_real" id="monto_real" required>
            <button type="submit">Cerrar Caja y Guardar Corte</button>
        </form>
    <?php endif; ?>

    <hr>

    <h2>Últimos Cortes de Caja</h2>
    <table border="1" cellpadding="6" cellspacing="0">
        <thead>
            <tr>
                <th>Turno</th>
                <th>Apertura</th>
                <th>Cierre</th>
                <th>Inicial</th>
                <th>Efectivo</th>
                <th>Transferencia</th>
                <th>Esperado</th>
                <th>Real</th>
                <th>Diferencia</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($historial && $historial->num_rows > 0): ?>
                <?php while ($c = $historial->fetch_assoc()): ?>
                    <tr>
                        <td>#<?= $c["id_corte"] ?></td>
                        <td><?= $c["fecha_apertura"] ?></td>
                        <td><?= $c["fecha_cierre"] ?></td>
                        <td>$<?= number_format($c["monto_inicial"], 2) ?></td>
                        <td>$<?= number_format($c["ventas_efectivo"], 2) ?></td>
                        <td>$<?= number_format($c["ventas_transferencia"], 2) ?></td>
                        <td>$<?= number_format($c["monto_esperado"], 2) ?></td>
                        <td>$<?= number_format($c["monto_real"], 2) ?></td>
                        <td>$<?= number_format($c["diferencia"], 2) ?></td>
                    </tr>
                <?php endwhile; ?>
            <?php else: ?>
                <tr>
                    <td colspan="9">Aún no hay cortes cerrados.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>

</body>
</html>