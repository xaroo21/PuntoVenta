<?php
require_once "conexion.php";

$nombreArchivo = "reporte_ventas_" . date("Y-m-d_H-i") . ".xls";

header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
header("Content-Disposition: attachment; filename=\"$nombreArchivo\"");
header("Pragma: no-cache");
header("Expires: 0");

echo "\xEF\xBB\xBF";

$sql = "
    SELECT 
        v.id_venta,
        v.id_corte,
        DATE(v.fecha) AS dia,
        TIME(v.fecha) AS hora,
        p.nombre AS producto,
        dv.cantidad,
        dv.precio_unitario,
        dv.subtotal,
        v.total,
        v.metodo_pago,
        p.existencia
    FROM ventas v
    INNER JOIN detalle_ventas dv ON v.id_venta = dv.id_venta
    INNER JOIN productos p ON dv.id_producto = p.id_producto
    ORDER BY v.id_venta DESC, dv.id_detalle ASC
";

$res = $conexion->query($sql);
$filas = [];
$totalCantidad = 0;
$totalSubtotal = 0.0;
$totalStock = 0;
$ventasSumadas = [];
$totalVentasUnicas = 0.0;

if ($res && $res->num_rows > 0) {
    while ($fila = $res->fetch_assoc()) {
        $filas[] = $fila;
        $totalCantidad += (int)$fila["cantidad"];
        $totalSubtotal += (float)$fila["subtotal"];
        $totalStock += (int)$fila["existencia"];

        $idV = (int)$fila["id_venta"];
        if (!isset($ventasSumadas[$idV])) {
            $ventasSumadas[$idV] = true;
            $totalVentasUnicas += (float)$fila["total"];
        }
    }
}

$ultimaFilaDatos = count($filas) + 1;
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<style>
    table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; }
    th { background-color: #1f2937; color: #ffffff; font-weight: bold; border: 1px solid #374151; padding: 6px; }
    td { border: 1px solid #d1d5db; padding: 5px; }
    .num { text-align: right; }
    .total-row td { background-color: #e5e7eb; font-weight: bold; border-top: 2px solid #111827; }
</style>
</head>
<body>
<table>
    <thead>
        <tr>
            <th>ID Venta</th>
            <th>Turno / Corte</th>
            <th>Fecha</th>
            <th>Hora</th>
            <th>Producto</th>
            <th>Cantidad Vendida</th>
            <th>Precio Unitario</th>
            <th>Subtotal</th>
            <th>Total Venta</th>
            <th>Metodo de Pago</th>
            <th>Existencia Actual</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($filas as $fila): ?>
            <tr>
                <td><?= (int)$fila["id_venta"] ?></td>
                <td><?= (int)$fila["id_corte"] ?></td>
                <td><?= htmlspecialchars($fila["dia"]) ?></td>
                <td><?= htmlspecialchars($fila["hora"]) ?></td>
                <td><?= htmlspecialchars($fila["producto"]) ?></td>
                <td class="num"><?= (int)$fila["cantidad"] ?></td>
                <td class="num"><?= number_format((float)$fila["precio_unitario"], 2, ".", "") ?></td>
                <td class="num"><?= number_format((float)$fila["subtotal"], 2, ".", "") ?></td>
                <td class="num"><?= number_format((float)$fila["total"], 2, ".", "") ?></td>
                <td><?= htmlspecialchars($fila["metodo_pago"]) ?></td>
                <td class="num"><?= (int)$fila["existencia"] ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (count($filas) > 0): ?>
            <tr class="total-row">
                <td colspan="5">TOTALES</td>
                <td class="num">=SUMA(F2:F<?= $ultimaFilaDatos ?>)</td>
                <td></td>
                <td class="num">=SUMA(H2:H<?= $ultimaFilaDatos ?>)</td>
                <td class="num"><?= number_format($totalVentasUnicas, 2, ".", "") ?></td>
                <td></td>
                <td class="num">=SUMA(K2:K<?= $ultimaFilaDatos ?>)</td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>
</body>
</html>
