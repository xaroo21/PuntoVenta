<?php
require_once "conexion.php";

// Revisar si hay una caja abierta actualmente
$cajaAbierta = null;
$sqlCaja = "SELECT * FROM cortes_caja WHERE estado = 'Abierta' ORDER BY id_corte DESC LIMIT 1";
$resCaja = $conexion->query($sqlCaja);

if ($resCaja && $resCaja->num_rows > 0) {
    $cajaAbierta = $resCaja->fetch_assoc();
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Punto de Venta</title>
    <link rel="stylesheet" href="css/estilos.css">
</head>

<body>
    <div class="contenedor">
        <header class="topbar">
            <h1>Punto de Venta</h1>
            <p class="subtitulo">Sistema local conectado a MySQL listo para operar.</p>
            <nav class="nav-links">
                <a href="index.php">Inicio</a>
                <a href="caja.php">Abrir / Corte de Caja</a>
                <a href="cobrar.php">Cobrar</a>
                <a href="inventario.php">Inventario</a>
                <a href="exportar_ventas.php">Descargar Excel</a>
            </nav>
        </header>

        <section class="card">
            <h2>Estado de Caja</h2>
            <?php if ($cajaAbierta): ?>
                <p>
                    <span class="badge badge-abierta">Caja Abierta</span>
                    Turno <strong>#<?= $cajaAbierta['id_corte'] ?></strong> —
                    Fondo inicial: <strong>$<?= number_format($cajaAbierta['monto_inicial'], 2) ?></strong>
                </p>
            <?php else: ?>
                <p>
                    <span class="badge badge-cerrada">Caja Cerrada</span>
                    Debes abrir caja antes de registrar ventas.
                </p>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2>Módulos del Sistema</h2>
            <div class="grid-modulos">
                <div class="modulo-box">
                    <div>
                        <h3>Apertura y Corte de Caja</h3>
                        <p>Inicia turno con fondo inicial y realiza el arqueo al cerrar.</p>
                    </div>
                    <div><a class="btn-accion" href="caja.php">Ir a Caja</a></div>
                </div>

                <div class="modulo-box">
                    <div>
                        <h3>Cobrar (POS)</h3>
                        <p>Arma el carrito, calcula cambio y registra ventas con ticket.</p>
                    </div>
                    <div><a class="btn-accion" href="cobrar.php">Ir a Cobrar</a></div>
                </div>

                <div class="modulo-box">
                    <div>
                        <h3>Inventario y Productos</h3>
                        <p>Registra categorías, productos, entradas de stock y movimientos.</p>
                    </div>
                    <div><a class="btn-accion" href="inventario.php">Ir a Inventario</a></div>
                </div>

                <div class="modulo-box">
                    <div>
                        <h3>Reporte en Excel</h3>
                        <p>Descarga ventas con día, hora, cantidades vendidas y existencia actual.</p>
                    </div>
                    <div><a class="btn-accion" href="exportar_ventas.php">Descargar Excel</a></div>
                </div>
            </div>
        </section>
    </div>
</body>

</html>
