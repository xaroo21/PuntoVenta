<?php
require_once "conexion.php";

$mensaje = "";
$error = "";
$cambioUltimaVenta = null;

// Verificar si hay caja abierta
$sqlCaja = "SELECT * FROM cortes_caja WHERE estado = 'Abierta' ORDER BY id_corte DESC LIMIT 1";
$resCaja = $conexion->query($sqlCaja);
$cajaAbierta = ($resCaja && $resCaja->num_rows > 0) ? $resCaja->fetch_assoc() : null;

// Procesar cobro
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["accion"]) && $_POST["accion"] === "cobrar") {
    if (!$cajaAbierta) {
        $error = "No puedes cobrar porque la caja está cerrada. Abre caja primero.";
    } else {
        $carritoJson = $_POST["carrito_json"] ?? "[]";
        $carrito = json_decode($carritoJson, true);
        $metodoPago = $_POST["metodo_pago"] ?? "Efectivo";
        $montoRecibido = floatval($_POST["monto_recibido"] ?? 0);

        if (!in_array($metodoPago, ["Efectivo", "Transferencia"], true)) {
            $error = "Método de pago no válido.";
        } elseif (!is_array($carrito) || count($carrito) === 0) {
            $error = "El carrito está vacío.";
        } else {
            $idCorte = intval($cajaAbierta["id_corte"]);

            // Agrupar cantidades por id_producto en caso de repetidos
            $cantidadesSolicitadas = [];
            foreach ($carrito as $item) {
                $idProd = intval($item["id_producto"] ?? 0);
                $cant = intval($item["cantidad"] ?? 0);
                if ($idProd > 0 && $cant > 0) {
                    if (!isset($cantidadesSolicitadas[$idProd])) {
                        $cantidadesSolicitadas[$idProd] = 0;
                    }
                    $cantidadesSolicitadas[$idProd] += $cant;
                }
            }

            if (count($cantidadesSolicitadas) === 0) {
                $error = "No hay productos válidos en el carrito.";
            } else {
                $conexion->begin_transaction();
                try {
                    $totalVenta = 0.00;
                    $itemsConfirmados = [];

                    // Validar existencias y obtener precio real desde BD
                    $stmtProd = $conexion->prepare("
                        SELECT id_producto, nombre, precio_venta, existencia, activo
                        FROM productos
                        WHERE id_producto = ?
                        FOR UPDATE
                    ");

                    foreach ($cantidadesSolicitadas as $idProd => $cantSol) {
                        $stmtProd->bind_param("i", $idProd);
                        $stmtProd->execute();
                        $resProd = $stmtProd->get_result();
                        $prodDb = $resProd->fetch_assoc();

                        if (!$prodDb || intval($prodDb["activo"]) !== 1) {
                            throw new Exception("Un producto del carrito no existe o está inactivo.");
                        }
                        if (intval($prodDb["existencia"]) < $cantSol) {
                            throw new Exception(
                                "Stock insuficiente para '" . $prodDb["nombre"] .
                                "' (Disponible: " . $prodDb["existencia"] . ", Solicitado: " . $cantSol . ")."
                            );
                        }

                        $precioUnit = floatval($prodDb["precio_venta"]);
                        $subtotal = round($precioUnit * $cantSol, 2);
                        $totalVenta = round($totalVenta + $subtotal, 2);

                        $itemsConfirmados[] = [
                            "id_producto" => intval($prodDb["id_producto"]),
                            "nombre" => $prodDb["nombre"],
                            "cantidad" => $cantSol,
                            "precio_unitario" => $precioUnit,
                            "subtotal" => $subtotal
                        ];
                    }
                    $stmtProd->close();

                    // Calcular monto recibido y cambio
                    if ($metodoPago === "Efectivo") {
                        if ($montoRecibido < $totalVenta) {
                            throw new Exception("El monto recibido ($" . number_format($montoRecibido, 2) . ") es menor al total ($" . number_format($totalVenta, 2) . ").");
                        }
                        $cambio = round($montoRecibido - $totalVenta, 2);
                    } else {
                        $montoRecibido = $totalVenta;
                        $cambio = 0.00;
                    }

                    // 1. Insertar venta
                    $stmtVenta = $conexion->prepare("
                        INSERT INTO ventas (id_corte, total, metodo_pago, monto_recibido, cambio)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmtVenta->bind_param("idsdd", $idCorte, $totalVenta, $metodoPago, $montoRecibido, $cambio);
                    $stmtVenta->execute();
                    $idVenta = $conexion->insert_id;
                    $stmtVenta->close();

                    // 2. Insertar detalle_ventas, descontar existencia y registrar movimiento
                    $stmtDetalle = $conexion->prepare("
                        INSERT INTO detalle_ventas (id_venta, id_producto, cantidad, precio_unitario, subtotal)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmtStock = $conexion->prepare("
                        UPDATE productos
                        SET existencia = existencia - ?
                        WHERE id_producto = ?
                    ");
                    $stmtMov = $conexion->prepare("
                        INSERT INTO movimientos_inventario (id_producto, tipo, cantidad, motivo)
                        VALUES (?, 'Salida', ?, ?)
                    ");

                    $motivoVenta = "Venta #" . $idVenta;

                    foreach ($itemsConfirmados as $it) {
                        $stmtDetalle->bind_param(
                            "iiidd",
                            $idVenta,
                            $it["id_producto"],
                            $it["cantidad"],
                            $it["precio_unitario"],
                            $it["subtotal"]
                        );
                        $stmtDetalle->execute();

                        $stmtStock->bind_param("ii", $it["cantidad"], $it["id_producto"]);
                        $stmtStock->execute();

                        $stmtMov->bind_param("iis", $it["id_producto"], $it["cantidad"], $motivoVenta);
                        $stmtMov->execute();
                    }

                    $stmtDetalle->close();
                    $stmtStock->close();
                    $stmtMov->close();

                    $conexion->commit();

                    $mensaje = "Venta #" . $idVenta . " registrada correctamente. Total: $" . number_format($totalVenta, 2);
                    if ($metodoPago === "Efectivo") {
                        $cambioUltimaVenta = $cambio;
                    }
                } catch (Exception $e) {
                    $conexion->rollback();
                    $error = $e->getMessage();
                }
            }
        }
    }
}

// Consultar productos activos actualizados
$productosDisponibles = [];
$resDisponibles = $conexion->query("
    SELECT id_producto, codigo, nombre, precio_venta, existencia
    FROM productos
    WHERE activo = 1
    ORDER BY nombre ASC
");
if ($resDisponibles) {
    while ($p = $resDisponibles->fetch_assoc()) {
        $productosDisponibles[] = $p;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cobrar - Punto de Venta</title>
    <link rel="stylesheet" href="css/estilos.css">
</head>
<body>
    <div class="contenedor">
        <header class="topbar">
            <h1>Punto de Venta — Cobro</h1>
            <nav class="nav-links">
                <a href="index.php">Inicio</a>
                <a href="caja.php">Caja</a>
                <a href="cobrar.php">Cobrar</a>
                <a href="inventario.php">Inventario</a>
            </nav>
        </header>

        <?php if ($mensaje): ?>
            <div class="alerta-ok">
                <?= htmlspecialchars($mensaje) ?>
                <?php if ($cambioUltimaVenta !== null): ?>
                    — Cambio: <strong>$<?= number_format($cambioUltimaVenta, 2) ?></strong>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alerta-error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if (!$cajaAbierta): ?>
            <section class="card">
                <p><strong>La caja está cerrada.</strong> Ve a <a href="caja.php">Caja</a> para iniciar turno antes de cobrar.</p>
            </section>
        <?php else: ?>
            <section class="card">
                <p><span class="badge badge-abierta">Turno Abierto #<?= $cajaAbierta["id_corte"] ?></span> Listo para registrar ventas.</p>

                <h2>Buscar / Agregar Producto</h2>
                <div class="form-simple" style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin-bottom:14px;">
                    <label>Código o nombre
                        <input type="text" id="buscador" placeholder="Escanea código o escribe nombre..." autofocus>
                    </label>
                    <button type="button" onclick="buscarYAgregar()">Agregar</button>

                    <label>O elige de la lista
                        <select id="select_producto">
                            <option value="">-- Selecciona un producto --</option>
                            <?php foreach ($productosDisponibles as $prod): ?>
                                <option value="<?= $prod["id_producto"] ?>" <?= intval($prod["existencia"]) <= 0 ? "disabled" : "" ?>>
                                    <?= htmlspecialchars($prod["nombre"]) ?>
                                    <?= $prod["codigo"] ? " [" . htmlspecialchars($prod["codigo"]) . "]" : "" ?>
                                    - $<?= number_format($prod["precio_venta"], 2) ?>
                                    (Stock: <?= $prod["existencia"] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" onclick="agregarDesdeSelect()">Agregar Seleccionado</button>
                </div>

                <h2>Carrito de Venta</h2>
                <div class="tabla-wrap">
                    <table id="tabla_carrito">
                        <thead>
                            <tr>
                                <th>Producto</th>
                                <th>Precio</th>
                                <th>Cantidad</th>
                                <th>Subtotal</th>
                                <th>Quitar</th>
                            </tr>
                        </thead>
                        <tbody id="cuerpo_carrito">
                            <tr><td colspan="5">Carrito vacío</td></tr>
                        </tbody>
                    </table>
                </div>

                <h3>Total a pagar: $<span id="texto_total">0.00</span></h3>

                <form method="POST" action="cobrar.php" id="form_cobro" class="form-simple" onsubmit="return prepararCobro()">
                    <input type="hidden" name="accion" value="cobrar">
                    <input type="hidden" name="carrito_json" id="carrito_json">

                    <label>Método de pago
                        <select name="metodo_pago" id="metodo_pago" onchange="toggleEfectivo()">
                            <option value="Efectivo">Efectivo</option>
                            <option value="Transferencia">Transferencia</option>
                        </select>
                    </label>

                    <span id="bloque_efectivo" style="display:inline-flex; gap:10px; align-items:flex-end;">
                        <label>Monto recibido ($)
                            <input type="number" step="0.01" min="0" name="monto_recibido" id="monto_recibido" oninput="calcularCambio()">
                        </label>
                        <div style="padding-bottom:8px;">
                            <strong>Cambio: $<span id="texto_cambio">0.00</span></strong>
                        </div>
                    </span>

                    <button type="submit">Finalizar Venta</button>
                    <button type="button" class="btn-sec" onclick="limpiarCarrito()">Vaciar Carrito</button>
                </form>
            </section>

            <script>
                const catalogo = <?= json_encode($productosDisponibles, JSON_UNESCAPED_UNICODE) ?>;
                let carrito = [];

                function agregarProductoPorId(idProd) {
                    const prod = catalogo.find(p => Number(p.id_producto) === Number(idProd));
                    if (!prod) return;

                    const stockDisp = Number(prod.existencia);
                    if (stockDisp <= 0) {
                        alert("Este producto no tiene existencia disponible.");
                        return;
                    }

                    const existente = carrito.find(item => Number(item.id_producto) === Number(prod.id_producto));
                    if (existente) {
                        if (existente.cantidad + 1 > stockDisp) {
                            alert("No hay más stock disponible de " + prod.nombre);
                            return;
                        }
                        existente.cantidad += 1;
                    } else {
                        carrito.push({
                            id_producto: Number(prod.id_producto),
                            nombre: prod.nombre,
                            precio_venta: Number(prod.precio_venta),
                            existencia: stockDisp,
                            cantidad: 1
                        });
                    }
                    renderCarrito();
                }

                function buscarYAgregar() {
                    const input = document.getElementById("buscador");
                    const term = input.value.trim().toLowerCase();
                    if (!term) return;

                    let encontrado = catalogo.find(p => p.codigo && String(p.codigo).toLowerCase() === term);
                    if (!encontrado) {
                        encontrado = catalogo.find(p => String(p.nombre).toLowerCase().includes(term));
                    }

                    if (!encontrado) {
                        alert("No se encontró ningún producto con: " + input.value);
                        return;
                    }

                    agregarProductoPorId(encontrado.id_producto);
                    input.value = "";
                    input.focus();
                }

                document.getElementById("buscador").addEventListener("keydown", function(e) {
                    if (e.key === "Enter") {
                        e.preventDefault();
                        buscarYAgregar();
                    }
                });

                function agregarDesdeSelect() {
                    const sel = document.getElementById("select_producto");
                    if (!sel.value) return;
                    agregarProductoPorId(Number(sel.value));
                }

                function cambiarCantidad(index, delta) {
                    const item = carrito[index];
                    if (!item) return;
                    const nuevaCant = item.cantidad + delta;
                    if (nuevaCant <= 0) {
                        carrito.splice(index, 1);
                    } else if (nuevaCant > item.existencia) {
                        alert("Stock máximo disponible: " + item.existencia);
                        return;
                    } else {
                        item.cantidad = nuevaCant;
                    }
                    renderCarrito();
                }

                function quitarItem(index) {
                    carrito.splice(index, 1);
                    renderCarrito();
                }

                function limpiarCarrito() {
                    carrito = [];
                    document.getElementById("monto_recibido").value = "";
                    renderCarrito();
                }

                function obtenerTotal() {
                    return carrito.reduce((acc, item) => acc + (item.precio_venta * item.cantidad), 0);
                }

                function renderCarrito() {
                    const tbody = document.getElementById("cuerpo_carrito");
                    if (carrito.length === 0) {
                        tbody.innerHTML = '<tr><td colspan="5">Carrito vacío</td></tr>';
                    } else {
                        tbody.innerHTML = carrito.map((item, idx) => {
                            const sub = item.precio_venta * item.cantidad;
                            return `
                                <tr>
                                    <td>${escapeHtml(item.nombre)}</td>
                                    <td>$${item.precio_venta.toFixed(2)}</td>
                                    <td>
                                        <button type="button" onclick="cambiarCantidad(${idx}, -1)">-</button>
                                        ${item.cantidad}
                                        <button type="button" onclick="cambiarCantidad(${idx}, 1)">+</button>
                                    </td>
                                    <td>$${sub.toFixed(2)}</td>
                                    <td><button type="button" class="btn-sec" onclick="quitarItem(${idx})">X</button></td>
                                </tr>
                            `;
                        }).join("");
                    }

                    const total = obtenerTotal();
                    document.getElementById("texto_total").textContent = total.toFixed(2);
                    calcularCambio();
                }

                function toggleEfectivo() {
                    const metodo = document.getElementById("metodo_pago").value;
                    const bloque = document.getElementById("bloque_efectivo");
                    bloque.style.display = (metodo === "Efectivo") ? "inline-flex" : "none";
                    calcularCambio();
                }

                function calcularCambio() {
                    const metodo = document.getElementById("metodo_pago").value;
                    const total = obtenerTotal();
                    const recibido = parseFloat(document.getElementById("monto_recibido").value) || 0;
                    const cambio = (metodo === "Efectivo" && recibido >= total) ? (recibido - total) : 0;
                    document.getElementById("texto_cambio").textContent = cambio.toFixed(2);
                }

                function prepararCobro() {
                    if (carrito.length === 0) {
                        alert("Agrega al menos un producto al carrito antes de cobrar.");
                        return false;
                    }
                    const metodo = document.getElementById("metodo_pago").value;
                    const total = obtenerTotal();
                    const recibido = parseFloat(document.getElementById("monto_recibido").value) || 0;

                    if (metodo === "Efectivo" && recibido < total) {
                        alert("El monto recibido es menor al total a pagar.");
                        return false;
                    }

                    document.getElementById("carrito_json").value = JSON.stringify(carrito);
                    return true;
                }

                function escapeHtml(text) {
                    const div = document.createElement("div");
                    div.textContent = text;
                    return div.innerHTML;
                }
            </script>
        <?php endif; ?>
    </div>
</body>
</html>
